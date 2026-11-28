<?php

namespace Forcada\Bandit\Selectors;

use Forcada\Bandit\Context;
use Forcada\Bandit\Contracts\Selector;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Math\Matrix;
use Forcada\Bandit\Snapshot;

/**
 * Chooses from a "linear" snapshot: the variant whose model expects the most of this
 * visitor, counting what it does not know yet in its favour.
 *
 * A variant that has not been seen enough has no model to trust. Each one gets an even
 * share of the visitors, and the rest go to the best of the others.
 */
final class LinearSelector implements Selector
{
    public function select(Snapshot $snapshot, Experiment $experiment, Context $context, float $random): string
    {
        $features = $experiment->features($context->attributes);
        $variants = $this->variants($snapshot, $experiment, count($features));

        if ($variants === []) {
            return $experiment->control;
        }

        ksort($variants, SORT_STRING);

        $unproven = array_keys(array_filter($variants, fn (array $model) => ! $model['proven']));
        $pick = (int) floor($random * count($variants));

        if ($pick < count($unproven)) {
            return (string) $unproven[$pick];
        }

        $alpha = (float) ($snapshot->payload['alpha'] ?? 1.0);
        $best = null;
        $bestScore = -INF;

        foreach ($variants as $variant => $model) {
            if (! $model['proven']) {
                continue;
            }

            $uncertainty = max(Matrix::dot($features, Matrix::multiply($model['inverse'], $features)), 0.0);
            $score = Matrix::dot($model['theta'], $features) + $alpha * sqrt($uncertainty);

            if ($score > $bestScore) {
                $best = (string) $variant;
                $bestScore = $score;
            }
        }

        return $best ?? (string) $unproven[array_key_last($unproven)];
    }

    public function serves(Snapshot $snapshot, Experiment $experiment, Context $context, string $variant): bool
    {
        return isset($snapshot->payload['variants'][$variant]) && $experiment->has($variant);
    }

    /**
     * The models that fit this experiment as it is declared now: of variants it still
     * has, and for as many features as it has today.
     *
     * @return array<string, array{theta: list<float>, inverse: list<list<float>>, proven: bool}>
     */
    private function variants(Snapshot $snapshot, Experiment $experiment, int $size): array
    {
        return array_filter(
            $snapshot->payload['variants'] ?? [],
            fn (array $model, string|int $variant) => $experiment->has((string) $variant)
                && count($model['theta'] ?? []) === $size
                && count($model['inverse'] ?? []) === $size,
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
