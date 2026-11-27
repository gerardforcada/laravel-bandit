<?php

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Policies\EpsilonGreedy;
use Forcada\Bandit\Policies\ThompsonSampling;
use Forcada\Bandit\Policies\Ucb1;

use function Forcada\Bandit\Tests\Unit\binary;
use function Forcada\Bandit\Tests\Unit\experiment;
use function Forcada\Bandit\Tests\Unit\numeric;
use function Forcada\Bandit\Tests\Unit\probability;

$arms = fn () => ['a' => binary(1000, 50), 'b' => binary(1000, 90), 'c' => binary(1000, 30)];

it('thompson sampling shares traffic by probability of being best', function () use ($arms) {
    $weights = (new ThompsonSampling(probability()))->allocate($arms(), experiment());

    expect(array_sum($weights))->toEqualWithDelta(1.0, 1e-9)
        ->and($weights['b'])->toBeGreaterThan(0.95)
        ->and($weights['b'])->toBeGreaterThan($weights['a'])
        ->and($weights['a'])->toBeGreaterThanOrEqual($weights['c']);
});

it('epsilon greedy exploits the best and explores the rest', function () use ($arms) {
    $weights = (new EpsilonGreedy)->allocate($arms(), experiment(['options' => ['epsilon' => 0.3]]));

    expect($weights['a'])->toEqualWithDelta(0.1, 1e-9)
        ->and($weights['b'])->toEqualWithDelta(0.8, 1e-9)
        ->and($weights['c'])->toEqualWithDelta(0.1, 1e-9);
});

it('epsilon greedy splits evenly without data', function () {
    $weights = (new EpsilonGreedy)->allocate(['a' => new ArmStats, 'b' => new ArmStats], experiment());

    expect($weights)->toEqual(['a' => 0.5, 'b' => 0.5]);
});

it('epsilon greedy is not fooled by one lucky impression', function () {
    $weights = (new EpsilonGreedy)->allocate(['a' => binary(1, 1), 'b' => binary(1000, 700)], experiment());

    expect($weights['b'])->toBeGreaterThan($weights['a']);
});

it('ucb1 plays untried variants first', function () {
    $weights = (new Ucb1)->allocate(['a' => binary(500, 50), 'b' => new ArmStats, 'c' => new ArmStats], experiment());

    expect($weights)->toEqual(['a' => 0.0, 'b' => 0.5, 'c' => 0.5]);
});

it('ucb1 picks the highest upper bound', function () {
    // The mean favours a, the bound favours the far less explored b.
    $weights = (new Ucb1)->allocate(['a' => binary(10000, 1000), 'b' => binary(10, 0)], experiment());

    expect($weights)->toEqual(['a' => 0.0, 'b' => 1.0]);

    $weights = (new Ucb1)->allocate(['a' => binary(10000, 1000), 'b' => binary(10000, 500)], experiment());

    expect($weights)->toEqual(['a' => 1.0, 'b' => 0.0]);
});

it('ucb1 scales numeric rewards', function () {
    $weights = (new Ucb1)->allocate([
        'a' => numeric(5000, array_fill(0, 500, 100.0)),
        'b' => numeric(5000, array_fill(0, 500, 40.0)),
    ], experiment(['reward' => 'numeric']));

    expect($weights)->toEqual(['a' => 1.0, 'b' => 0.0]);
});
