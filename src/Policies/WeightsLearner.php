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
 * Statuses are recomputed from the current results on every run, so a retired variant
 * comes back by itself when decay or a new variant changes the picture.
 */
final class WeightsLearner implements Learner
{
    public function __construct(
        private readonly Allocator $allocator,
        private readonly ProbabilityOfBest $probability,
    ) {}

    public function learn(Experiment $experiment, array $stats, int $version): Snapshot
    {
        $stats[Snapshot::ALL] ??= [];
        $payload = [];

        foreach ($stats as $segment => $results) {
            $arms = [];

            foreach ($experiment->variants as $variant) {
                $arms[$variant] = $results[$variant] ?? new ArmStats;
            }

            $payload[$segment] = $this->segment($experiment, $arms);
        }

        return new Snapshot($experiment->name, Snapshot::WEIGHTS, $version, $experiment->control, $payload);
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
        $entries = [];

        foreach ($arms as $name => $arm) {
            $entries[$name] = [
                'weight' => $total > 0.0 ? round(($weights[$name] ?? 0.0) / $total, 6) : 0.0,
                'status' => $statuses[$name]->value,
            ];
        }

        return $entries;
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

        if ($experiment->winnerAbove !== null) {
            $active = array_keys(array_filter($statuses, fn (VariantStatus $status) => $status === VariantStatus::Active));
            $winner = array_keys($best, max($best), true)[0];

            if ($best[$winner] >= $experiment->winnerAbove && array_filter($active, $judged) === $active) {
                $statuses = array_map(fn () => VariantStatus::Retired, $statuses);
                $statuses[$winner] = VariantStatus::Winner;
            }
        }

        return $statuses;
    }
}
