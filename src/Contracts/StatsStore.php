<?php

namespace Forcada\Bandit\Contracts;

use Forcada\Bandit\Stats\Bucket;

interface StatsStore
{
    /**
     * Add results to a variant. $at is the unix time they happened, now when null.
     */
    public function record(
        string $experiment,
        string $segment,
        string $variant,
        int $impressions = 0,
        int $rewards = 0,
        float $rewardSum = 0.0,
        float $rewardSquares = 0.0,
        ?int $at = null,
    ): void;

    /**
     * @return list<Bucket>
     */
    public function buckets(string $experiment, ?int $since = null): array;
}
