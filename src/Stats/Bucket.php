<?php

namespace Forcada\Bandit\Stats;

use Forcada\Bandit\ArmStats;

/**
 * Results of one variant during one time bucket.
 */
final readonly class Bucket
{
    public function __construct(
        public string $segment,
        public string $variant,
        public int $start,
        public ArmStats $stats,
    ) {}
}
