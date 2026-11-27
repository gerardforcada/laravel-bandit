<?php

namespace Forcada\Bandit\Stats;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Clock;
use Forcada\Bandit\Contracts\StatsStore;

/**
 * In-memory store for tests and simulations.
 */
final class ArrayStatsStore implements StatsStore
{
    /** @var array<string, array<string, Bucket>> */
    private array $buckets = [];

    public function __construct(private readonly int $bucketSize = 3600) {}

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
        $start = intdiv($at ?? Clock::now(), $this->bucketSize) * $this->bucketSize;
        $key = "{$segment}|{$variant}|{$start}";
        $current = $this->buckets[$experiment][$key] ?? new Bucket($segment, $variant, $start, new ArmStats);

        $this->buckets[$experiment][$key] = new Bucket($segment, $variant, $start, $current->stats->plus(
            new ArmStats($impressions, $rewards, $rewardSum, $rewardSquares),
        ));
    }

    public function buckets(string $experiment, ?int $since = null): array
    {
        return array_values(array_filter(
            $this->buckets[$experiment] ?? [],
            fn (Bucket $bucket) => $since === null || $bucket->start > $since - $this->bucketSize,
        ));
    }
}
