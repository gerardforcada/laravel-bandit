<?php

namespace Forcada\Bandit\Policies;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Contracts\Allocator;
use Forcada\Bandit\Experiment;

/**
 * Sends all traffic to the variant with the highest upper confidence bound, so it only
 * changes its mind when the learner runs. Variants without impressions go first.
 * Numeric means above 1 are scaled by the highest one, since the bound assumes rewards in [0, 1].
 */
final class Ucb1 implements Allocator
{
    public function allocate(array $arms, Experiment $experiment): array
    {
        $unplayed = array_keys(array_filter($arms, fn (ArmStats $arm) => $arm->impressions < 1.0));

        if ($unplayed !== []) {
            return $this->split($arms, $unplayed);
        }

        $total = array_sum(array_map(fn (ArmStats $arm) => $arm->impressions, $arms));
        $means = array_map(fn (ArmStats $arm) => $arm->mean($experiment->reward), $arms);
        $scale = max(max($means), 0.0) > 1.0 ? max($means) : 1.0;
        $scores = [];

        foreach ($arms as $name => $arm) {
            $scores[$name] = $means[$name] / $scale + sqrt(2.0 * log($total) / $arm->impressions);
        }

        return $this->split($arms, array_keys($scores, max($scores), true));
    }

    /**
     * @param  array<string, ArmStats>  $arms
     * @param  list<string>  $chosen
     * @return array<string, float>
     */
    private function split(array $arms, array $chosen): array
    {
        $weights = [];

        foreach ($arms as $name => $arm) {
            $weights[$name] = in_array($name, $chosen, true) ? 1.0 / count($chosen) : 0.0;
        }

        return $weights;
    }
}
