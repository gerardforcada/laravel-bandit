<?php

namespace Forcada\Bandit\Policies;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Contracts\Allocator;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\RewardType;

/**
 * Spreads a fixed share of traffic evenly over all variants and gives the rest to the best one so far.
 *
 * Options: epsilon (default 0.1).
 */
final class EpsilonGreedy implements Allocator
{
    public function allocate(array $arms, Experiment $experiment): array
    {
        $epsilon = min(max((float) ($experiment->options['epsilon'] ?? 0.1), 0.0), 1.0);
        $means = array_map(fn (ArmStats $arm) => $this->mean($arm, $experiment->reward), $arms);
        $best = array_keys($means, max($means), true);
        $explore = $epsilon / count($arms);
        $exploit = (1.0 - $epsilon) / count($best);
        $weights = [];

        foreach ($arms as $name => $arm) {
            $weights[$name] = $explore + (in_array($name, $best, true) ? $exploit : 0.0);
        }

        return $weights;
    }

    /**
     * Binary means are smoothed with a uniform prior so one early conversion does not take the lead.
     */
    private function mean(ArmStats $arm, RewardType $type): float
    {
        return $type === RewardType::Binary
            ? ($arm->rewards + 1.0) / ($arm->impressions + 2.0)
            : $arm->mean($type);
    }
}
