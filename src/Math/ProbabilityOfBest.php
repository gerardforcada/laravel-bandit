<?php

namespace Forcada\Bandit\Math;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\RewardType;

/**
 * Estimates, by sampling each variant's posterior, how likely each one is to be the best.
 */
final class ProbabilityOfBest
{
    public function __construct(private readonly Sampler $sampler) {}

    /**
     * @param  array<string, ArmStats>  $arms
     * @return array<string, float> variant => probability, adding up to 1
     */
    public function compute(array $arms, RewardType $type, int $draws = 10000): array
    {
        ksort($arms, SORT_STRING);
        $names = array_keys($arms);

        if (count($names) <= 1) {
            return array_fill_keys($names, 1.0);
        }

        $draw = $type === RewardType::Binary ? $this->binary($arms) : $this->numeric($arms);
        $wins = array_fill_keys($names, 0);
        $draws = max($draws, 1);

        for ($i = 0; $i < $draws; $i++) {
            $best = null;
            $bestValue = -INF;

            foreach ($names as $name) {
                $value = $draw($name);

                if ($value > $bestValue) {
                    $best = $name;
                    $bestValue = $value;
                }
            }

            $wins[$best]++;
        }

        return array_map(fn (int $count) => fdiv($count, $draws), $wins);
    }

    /**
     * Beta posterior over the conversion rate, from a uniform prior.
     *
     * @param  array<string, ArmStats>  $arms
     */
    private function binary(array $arms): callable
    {
        return function (string $name) use ($arms) {
            $arm = $arms[$name];

            return $this->sampler->beta(
                1.0 + max($arm->rewards, 0.0),
                1.0 + max($arm->impressions - $arm->rewards, 0.0),
            );
        };
    }

    /**
     * Normal posterior over the mean reward per impression. Each variant's variance is
     * blended with one observation of the pooled variance, so a variant with little or
     * no data stays uncertain instead of looking settled.
     *
     * @param  array<string, ArmStats>  $arms
     */
    private function numeric(array $arms): callable
    {
        $pooled = array_reduce($arms, fn (ArmStats $sum, ArmStats $arm) => $sum->plus($arm), new ArmStats);
        $pooledMean = $pooled->mean(RewardType::Numeric);
        $pooledVariance = $pooled->variance() > 0.0 ? $pooled->variance() : 1.0;
        $params = [];

        foreach ($arms as $name => $arm) {
            $n = $arm->impressions;

            $params[$name] = $n > 0.0
                ? [$arm->mean(RewardType::Numeric), sqrt(($n * $arm->variance() + $pooledVariance) / (($n + 1.0) * $n))]
                : [$pooledMean, sqrt($pooledVariance)];
        }

        return fn (string $name) => $params[$name][0] + $params[$name][1] * $this->sampler->normal();
    }
}
