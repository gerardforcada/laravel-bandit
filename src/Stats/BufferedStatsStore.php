<?php

namespace Forcada\Bandit\Stats;

use Forcada\Bandit\Clock;
use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Snapshot;
use Illuminate\Contracts\Cache\Repository;

/**
 * Counts events in a cache store and moves them to another stats store in batches.
 *
 * Counters are kept per time slot. Only closed slots are flushed, so a flush never
 * races with the increments of the slot being written. The cache store needs atomic
 * increments; it may be local to the node, since every node flushes what it buffered.
 */
final class BufferedStatsStore implements StatsStore
{
    private const SCALE = 1_000_000;

    private const METRICS = ['impressions', 'rewards', 'reward_sum', 'reward_squares'];

    public function __construct(
        private readonly StatsStore $sink,
        private readonly Repository $cache,
        private readonly ExperimentRepository $experiments,
        private readonly int $interval,
    ) {}

    public function record(
        string $experiment,
        string $segment,
        string $variant,
        int $impressions = 0,
        int $rewards = 0,
        float $rewardSum = 0.0,
        float $rewardSquares = 0.0,
        ?int $at = null,
    ): void {
        $slot = $this->slot($at ?? Clock::now());

        $amounts = [
            'impressions' => $impressions,
            'rewards' => $rewards,
            'reward_sum' => (int) round($rewardSum * self::SCALE),
            'reward_squares' => (int) round($rewardSquares * self::SCALE),
        ];

        foreach (array_filter($amounts) as $metric => $amount) {
            $key = $this->key($slot, $experiment, $segment, $variant, $metric);
            $this->cache->add($key, 0, $this->ttl());
            $this->cache->increment($key, $amount);
        }
    }

    public function buckets(string $experiment, ?int $since = null): array
    {
        return $this->sink->buckets($experiment, $since);
    }

    /**
     * Move every closed slot that is still buffered to the sink. When there is none it
     * costs one cache read, so it can run after every request.
     */
    public function flush(): void
    {
        $current = $this->slot(Clock::now());
        $oldest = $current - intdiv($this->ttl(), $this->interval);
        $from = max((int) $this->cache->get('bandit:buffer:cursor', 0) + 1, $oldest);

        if ($from >= $current) {
            return;
        }

        for ($slot = $from; $slot < $current; $slot++) {
            if ($this->cache->add("bandit:buffer:flushing:{$slot}", 1, $this->ttl())) {
                $this->flushSlot($slot);
            }
        }

        $this->cache->put('bandit:buffer:cursor', $current - 1, $this->ttl());
    }

    private function flushSlot(int $slot): void
    {
        foreach ($this->experiments->all() as $experiment) {
            foreach ($experiment->variants as $variant) {
                $keys = [];

                foreach (self::METRICS as $metric) {
                    $keys[$metric] = $this->key($slot, $experiment->name, Snapshot::ALL, $variant, $metric);
                }

                $values = $this->cache->many(array_values($keys));
                $amounts = array_map(fn (string $key) => (int) ($values[$key] ?? 0), $keys);

                if (array_filter($amounts) === []) {
                    continue;
                }

                $this->cache->deleteMultiple(array_values($keys));

                $this->sink->record(
                    $experiment->name,
                    Snapshot::ALL,
                    $variant,
                    $amounts['impressions'],
                    $amounts['rewards'],
                    $amounts['reward_sum'] / self::SCALE,
                    $amounts['reward_squares'] / self::SCALE,
                    $slot * $this->interval,
                );
            }
        }
    }

    private function slot(int $time): int
    {
        return intdiv($time, $this->interval);
    }

    private function ttl(): int
    {
        return max($this->interval * 30, 300);
    }

    private function key(int $slot, string $experiment, string $segment, string $variant, string $metric): string
    {
        return "bandit:buffer:{$slot}:{$experiment}:{$segment}:{$variant}:{$metric}";
    }
}
