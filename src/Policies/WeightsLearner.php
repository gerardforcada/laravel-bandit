<?php

namespace Forcada\Bandit\Policies;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Contracts\Allocator;
use Forcada\Bandit\Contracts\Learner;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Math\ProbabilityOfBest;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\VariantStatus;

/**
 * Builds a "weights" snapshot from an allocator, applying the experiment's promotion rules.
 * An experiment with segments gets weights for everyone together, used wherever a segment
 * has none of its own, and weights for each segment that has enough results.
 * Statuses are recomputed from the current results on every run. A variant retired
 * because a winner was declared comes back when the winner no longer qualifies, as when
 * a new variant joins. A variant retired by the floor gets no traffic, so its results
 * only change, and it only comes back, when the experiment lets results decay.
 */
final class WeightsLearner implements Learner
{
    public function __construct(
        private readonly Allocator $allocator,
        private readonly ProbabilityOfBest $probability,
    ) {}

    public function learn(Experiment $experiment, array $stats, int $version): Snapshot
    {
        $payload = [Snapshot::ALL => $this->segment($experiment, $this->arms($experiment, $this->pooled($stats)))];

        foreach ($experiment->segments === [] ? [] : $experiment->segmentKeys() as $segment) {
            $arms = $this->arms($experiment, $stats[$segment] ?? []);

            // A segment in which no variant has been seen enough follows everyone's weights.
            if (max(array_map(fn (ArmStats $arm) => $arm->impressions, $arms)) >= $experiment->minImpressions) {
                $payload[$segment] = $this->segment($experiment, $arms);
            }
        }

        return new Snapshot($experiment->name, Snapshot::WEIGHTS, $version, $experiment->control, $payload);
    }

    /**
     * The results of every segment added up, whatever the experiment declares today.
     *
     * @param  array<string, array<string, ArmStats>>  $stats
     * @return array<string, ArmStats>
     */
    private function pooled(array $stats): array
    {
        $pooled = [];

        foreach ($stats as $arms) {
            foreach ($arms as $variant => $arm) {
                $pooled[$variant] = ($pooled[$variant] ?? new ArmStats)->plus($arm);
            }
        }

        return $pooled;
    }

    /**
     * @param  array<string, ArmStats>  $results
     * @return array<string, ArmStats> one entry per variant of the experiment, in its order
     */
    private function arms(Experiment $experiment, array $results): array
    {
        $arms = [];

        foreach ($experiment->variants as $variant) {
            $arms[$variant] = $results[$variant] ?? new ArmStats;
        }

        return $arms;
    }

    /**
     * @param  array<string, ArmStats>  $arms
     * @return array<string, array{weight: float, status: string}>
     */
    private function segment(Experiment $experiment, array $arms): array
    {
        $statuses = $this->statuses($experiment, $arms);
        $serving = array_filter($arms, fn (string $name) => $statuses[$name] !== VariantStatus::Retired, ARRAY_FILTER_USE_KEY);
        $weights = count($serving) === 1 ? [array_key_first($serving) => 1.0] : $this->allocator->allocate($serving, $experiment);
        $total = array_sum($weights);
        $weights = array_map(fn (float $weight) => $total > 0.0 ? $weight / $total : 1.0 / count($weights), $weights);
        $weights = $this->cap($weights, $serving, $experiment->minImpressions);
        $entries = [];

        foreach ($arms as $name => $arm) {
            $entries[$name] = [
                'weight' => round($weights[$name] ?? 0.0, 6),
                'status' => $statuses[$name]->value,
            ];
        }

        return $entries;
    }

    /**
     * Hold every variant that is short of impressions to an even share at most. A policy
     * is optimistic about a variant it knows nothing about, and would otherwise send it
     * most of the traffic before there is any evidence for it. What is taken from such a
     * variant goes to the others in proportion to their shares.
     *
     * @param  array<string, float>  $weights  shares adding up to 1
     * @param  array<string, ArmStats>  $arms
     * @return array<string, float>
     */
    private function cap(array $weights, array $arms, int $minImpressions): array
    {
        $limit = 1.0 / count($weights);
        $held = [];

        while (true) {
            $over = array_filter(
                $weights,
                fn (float $weight, string|int $name) => ! isset($held[$name]) && $arms[$name]->impressions < $minImpressions && $weight > $limit + 1e-12,
                ARRAY_FILTER_USE_BOTH,
            );

            if ($over === []) {
                return $weights;
            }

            $excess = 0.0;

            foreach ($over as $name => $weight) {
                $excess += $weight - $limit;
                $weights[$name] = $limit;
                $held[$name] = true;
            }

            $free = array_diff_key($weights, $held);
            $freeTotal = array_sum($free);

            foreach ($free as $name => $weight) {
                $weights[$name] += $freeTotal > 0.0 ? $excess * $weight / $freeTotal : $excess / count($free);
            }
        }
    }

    /**
     * @param  array<string, ArmStats>  $arms
     * @return array<string, VariantStatus>
     */
    private function statuses(Experiment $experiment, array $arms): array
    {
        $statuses = array_map(fn () => VariantStatus::Active, $arms);

        if (count($arms) < 2 || ($experiment->retireBelow === null && $experiment->winnerAbove === null)) {
            return $statuses;
        }

        $best = $this->probability->compute($arms, $experiment->reward, (int) ($experiment->options['draws'] ?? 10000));
        $judged = fn (string $name) => $arms[$name]->impressions >= $experiment->minImpressions;

        if ($experiment->retireBelow !== null) {
            $leader = array_keys($best, max($best), true)[0];

            foreach ($best as $name => $probability) {
                if ($name !== $leader && $judged($name) && $probability < $experiment->retireBelow) {
                    $statuses[$name] = VariantStatus::Retired;
                }
            }
        }

        // A retired variant has been judged already, so asking every variant to be judged
        // asks it of the ones still serving.
        if ($experiment->winnerAbove !== null && array_filter(array_keys($arms), $judged) === array_keys($arms)) {
            $winner = array_keys($best, max($best), true)[0];

            if ($best[$winner] >= $experiment->winnerAbove) {
                $statuses = array_map(fn () => VariantStatus::Retired, $statuses);
                $statuses[$winner] = VariantStatus::Winner;
            }
        }

        return $statuses;
    }
}
