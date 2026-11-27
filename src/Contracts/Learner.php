<?php

namespace Forcada\Bandit\Contracts;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Snapshot;

/**
 * The offline half of a policy: turns accumulated results into a snapshot.
 */
interface Learner
{
    /**
     * @param  array<string, array<string, ArmStats>>  $stats  segment => variant => results
     */
    public function learn(Experiment $experiment, array $stats, int $version): Snapshot;
}
