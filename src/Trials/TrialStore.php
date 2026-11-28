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
     * The visitor's trial for this variant, opened now unless one is already open.
     *
     * @return array{0: Trial, 1: bool} the trial, and whether it was opened by this call
     */
    public function open(Experiment $experiment, string $visitor, string $variant, string $segment): array
    {
        $key = $this->key('trial', $experiment, $visitor);
        $trial = new Trial($variant, $segment, Clock::now());
        $data = ['variant' => $variant, 'segment' => $segment, 'started_at' => $trial->startedAt];

        if ($this->cache->add($key, $data, $experiment->window)) {
            return [$trial, true];
        }

        $current = $this->current($experiment, $visitor);

        if ($current?->variant === $variant) {
            return [$current, false];
        }

        $this->cache->put($key, $data, $experiment->window);

        return [$trial, true];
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
