<?php

namespace Forcada\Bandit\Selectors;

use Forcada\Bandit\Context;
use Forcada\Bandit\Contracts\Selector;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\VariantStatus;

/**
 * Weighted random choice over a "weights" snapshot. Variants are walked in byte order
 * so every implementation maps the same random number to the same variant.
 */
final class WeightedSelector implements Selector
{
    public function select(Snapshot $snapshot, Experiment $experiment, Context $context, float $random): string
    {
        $weights = [];

        foreach ($this->entries($snapshot, $experiment, $context) as $variant => $entry) {
            $weight = (float) ($entry['weight'] ?? 0.0);

            if ($weight > 0.0 && ($entry['status'] ?? null) !== VariantStatus::Retired->value && $experiment->has((string) $variant)) {
                $weights[(string) $variant] = $weight;
            }
        }

        if ($weights === []) {
            return $experiment->control;
        }

        ksort($weights, SORT_STRING);
        $target = $random * array_sum($weights);
        $cumulative = 0.0;

        foreach ($weights as $variant => $weight) {
            $cumulative += $weight;

            if ($target < $cumulative) {
                return $variant;
            }
        }

        return array_key_last($weights);
    }

    public function serves(Snapshot $snapshot, Experiment $experiment, Context $context, string $variant): bool
    {
        $entry = $this->entries($snapshot, $experiment, $context)[$variant] ?? null;

        return $entry !== null
            && $experiment->has($variant)
            && ($entry['status'] ?? null) !== VariantStatus::Retired->value;
    }

    /**
     * @return array<string, array{weight?: float, status?: string}>
     */
    private function entries(Snapshot $snapshot, Experiment $experiment, Context $context): array
    {
        return $snapshot->payload[$context->segment($experiment)] ?? $snapshot->payload[Snapshot::ALL] ?? [];
    }
}
