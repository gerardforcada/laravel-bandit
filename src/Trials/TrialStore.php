<?php

namespace Forcada\Bandit\Trials;

use Forcada\Bandit\Clock;
use Forcada\Bandit\Experiment;
use Illuminate\Contracts\Cache\Repository;

/**
 * Tracks which visitors have an open trial, so an impression is counted once per
 * attribution window and a reward once per impression. The cache store must be shared
 * by every node serving the application.
 */
final class TrialStore
{
    public function __construct(private readonly Repository $cache) {}

    /**
     * Open a trial. False when the visitor already has one for this variant.
     */
    public function open(Experiment $experiment, string $visitor, string $variant, string $segment): bool
    {
        $key = $this->key('trial', $experiment, $visitor);
        $trial = ['variant' => $variant, 'segment' => $segment, 'started_at' => Clock::now()];

        if ($this->cache->add($key, $trial, $experiment->window)) {
            return true;
        }

        if ($this->current($experiment, $visitor)?->variant === $variant) {
            return false;
        }

        $this->cache->put($key, $trial, $experiment->window);

        return true;
    }

    public function current(Experiment $experiment, string $visitor): ?Trial
    {
        $trial = $this->cache->get($this->key('trial', $experiment, $visitor));

        return is_array($trial)
            ? new Trial((string) $trial['variant'], (string) $trial['segment'], (int) $trial['started_at'])
            : null;
    }

    /**
     * Claim the trial's single reward. False when it was already claimed.
     */
    public function convert(Experiment $experiment, string $visitor, Trial $trial): bool
    {
        $remaining = max($trial->startedAt + $experiment->window - Clock::now(), 1);

        return $this->cache->add(
            $this->key('converted', $experiment, $visitor).':'.$trial->startedAt,
            1,
            $remaining,
        );
    }

    private function key(string $kind, Experiment $experiment, string $visitor): string
    {
        return "bandit:{$kind}:{$experiment->name}:".sha1($visitor);
    }
}
