<?php

namespace Forcada\Bandit\Tests\Unit;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Math\ProbabilityOfBest;
use Forcada\Bandit\Math\Sampler;
use Random\Engine\Mt19937;
use Random\Randomizer;

function sampler(int $seed = 42): Sampler
{
    return new Sampler(new Randomizer(new Mt19937($seed)));
}

function probability(int $seed = 42): ProbabilityOfBest
{
    return new ProbabilityOfBest(sampler($seed));
}

function binary(float $impressions, float $rewards): ArmStats
{
    return new ArmStats($impressions, $rewards, $rewards, $rewards);
}

/**
 * @param  list<float>  $values  One reward per converting impression.
 */
function numeric(float $impressions, array $values): ArmStats
{
    return new ArmStats($impressions, count($values), array_sum($values), array_sum(array_map(fn ($v) => $v * $v, $values)));
}

/**
 * @param  array<string, mixed>  $definition
 */
function experiment(array $definition = []): Experiment
{
    return Experiment::fromArray('hero', $definition + ['variants' => ['a', 'b', 'c'], 'goal' => 'signup']);
}
