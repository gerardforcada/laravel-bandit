<?php

namespace Forcada\Bandit\Contracts;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Experiment;

/**
 * A policy that expresses its decision as a share of traffic per variant.
 */
interface Allocator
{
    /**
     * @param  array<string, ArmStats>  $arms  variant => results
     * @return array<string, float> variant => share, adding up to 1
     */
    public function allocate(array $arms, Experiment $experiment): array;
}
