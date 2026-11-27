<?php

namespace Forcada\Bandit\Stats;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Clock;
use Forcada\Bandit\Contracts\StatsStore;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Keeps results in time-bucketed rows, written with one atomic increment per event.
 */
final class DatabaseStatsStore implements StatsStore
{
    public const TABLE = 'bandit_stats';

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly ?string $connection,
        private readonly int $bucketSize,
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
        $key = [
            'experiment' => $experiment,
            'segment' => $segment,
            'variant' => $variant,
            'bucket' => intdiv($at ?? Clock::now(), $this->bucketSize) * $this->bucketSize,
        ];

        $increment = fn () => $this->table()->where($key)->incrementEach([
            'impressions' => $impressions,
            'rewards' => $rewards,
            'reward_sum' => $rewardSum,
            'reward_squares' => $rewardSquares,
        ]);

        if ($increment() === 0) {
            $this->table()->insertOrIgnore($key);
            $increment();
        }
    }

    public function buckets(string $experiment, ?int $since = null): array
    {
        return $this->table()
            ->where('experiment', $experiment)
            ->when($since !== null, fn (Builder $query) => $query->where('bucket', '>', $since - $this->bucketSize))
            ->orderBy('bucket')
            ->get()
            ->map(fn (object $row) => new Bucket(
                $row->segment,
                $row->variant,
                (int) $row->bucket,
                new ArmStats((float) $row->impressions, (float) $row->rewards, (float) $row->reward_sum, (float) $row->reward_squares),
            ))
            ->all();
    }

    private function table(): Builder
    {
        return $this->connections->connection($this->connection)->table(self::TABLE);
    }
}
