<?php

namespace Forcada\Bandit\Policies;

use Forcada\Bandit\Contracts\Learner;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Math\Matrix;
use Forcada\Bandit\RewardType;
use Forcada\Bandit\Snapshot;

/**
 * LinUCB: for each variant, a linear model of the reward as a function of the visitor's
 * attributes. Where independent segments each learn alone, the model shares what it
 * learns: mobile visitors from Spain inform what is expected of mobile visitors and of
 * visitors from Spain.
 *
 * The attributes are the experiment's declared segments, and the model is fitted from
 * the results kept per segment, so it needs no record of single visitors.
 *
 * Options: alpha, how much an uncertain estimate is favoured (default 1.0), and lambda,
 * the ridge that keeps the model defined before there is data (default 1.0). The rules
 * about retiring and winners do not apply: no variant wins for everyone.
 */
final class LinUcb implements Learner
{
    private const PRECISION = 8;

    public function learn(Experiment $experiment, array $stats, int $version): Snapshot
    {
        $lambda = max((float) ($experiment->options['lambda'] ?? 1.0), 1e-6);
        $size = count($experiment->features([]));
        $variants = [];

        foreach ($experiment->variants as $variant) {
            $gram = Matrix::identity($size, $lambda);
            $moment = array_fill(0, $size, 0.0);
            $impressions = 0.0;

            foreach ($stats as $segment => $arms) {
                $features = $experiment->featuresOf((string) $segment);
                $arm = $arms[$variant] ?? null;

                if ($features === null || $arm === null) {
                    continue;
                }

                $reward = $experiment->reward === RewardType::Binary ? $arm->rewards : $arm->rewardSum;
                $gram = Matrix::addOuter($gram, $features, $arm->impressions);
                $impressions += $arm->impressions;

                foreach ($features as $index => $feature) {
                    $moment[$index] += $reward * $feature;
                }
            }

            $inverse = Matrix::inverse($gram);

            $variants[$variant] = [
                'theta' => array_map(fn (float $value) => round($value, self::PRECISION), Matrix::multiply($inverse, $moment)),
                'inverse' => array_map(fn (array $row) => array_map(fn (float $value) => round($value, self::PRECISION), $row), $inverse),
                'proven' => $impressions >= $experiment->minImpressions,
            ];
        }

        return new Snapshot($experiment->name, Snapshot::LINEAR, $version, $experiment->control, [
            'alpha' => max((float) ($experiment->options['alpha'] ?? 1.0), 0.0),
            'variants' => $variants,
        ]);
    }
}
