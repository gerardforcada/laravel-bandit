<?php

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\RewardType;

use function Forcada\Bandit\Tests\Unit\binary;
use function Forcada\Bandit\Tests\Unit\numeric;
use function Forcada\Bandit\Tests\Unit\probability;

it('splits evenly without data', function () {
    $best = probability()->compute(['a' => new ArmStats, 'b' => new ArmStats, 'c' => new ArmStats], RewardType::Binary, 30000);

    expect(array_sum($best))->toEqualWithDelta(1.0, 1e-9);

    foreach ($best as $probability) {
        expect($probability)->toEqualWithDelta(1 / 3, 0.02);
    }
});

it('matches the exact answer for two uniform priors against one observed arm', function () {
    // P(Beta(2,1) > Beta(1,1)) = 2/3.
    $best = probability()->compute(['a' => binary(1, 1), 'b' => new ArmStats], RewardType::Binary, 60000);

    expect($best['a'])->toEqualWithDelta(2 / 3, 0.01);
});

it('favours the better converting variant', function () {
    $best = probability()->compute([
        'a' => binary(2000, 100),
        'b' => binary(2000, 160),
        'c' => binary(2000, 60),
    ], RewardType::Binary);

    expect($best['b'])->toBeGreaterThan(0.99)->and($best['c'])->toBeLessThan(0.001);
});

it('stays uncertain when the data is thin', function () {
    $best = probability()->compute(['a' => binary(20, 1), 'b' => binary(20, 2)], RewardType::Binary);

    expect($best['b'])->toBeGreaterThan(0.5)->toBeLessThan(0.9);
});

it('gives a single variant everything', function () {
    expect(probability()->compute(['a' => binary(10, 1)], RewardType::Binary))->toBe(['a' => 1.0]);
});

it('favours the higher value per impression for numeric rewards', function () {
    $best = probability()->compute([
        'cheap' => numeric(1000, array_fill(0, 200, 10.0)),
        'dear' => numeric(1000, array_fill(0, 100, 50.0)),
    ], RewardType::Numeric);

    // 2.0 against 5.0 per impression: fewer conversions, more revenue.
    expect($best['dear'])->toBeGreaterThan(0.99);
});

it('keeps exploring a numeric variant without data', function () {
    $best = probability()->compute([
        'a' => numeric(500, array_fill(0, 50, 20.0)),
        'b' => new ArmStats,
    ], RewardType::Numeric);

    expect($best['b'])->toBeGreaterThan(0.2)->toBeLessThan(0.8);
});

it('handles numeric variants that never converted', function () {
    $best = probability()->compute(['a' => numeric(50, []), 'b' => numeric(50, [])], RewardType::Numeric);

    expect($best['a'])->toEqualWithDelta(0.5, 0.05);
});
