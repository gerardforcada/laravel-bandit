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

it('follows the documented normal posterior for numeric rewards', function () {
    // a: 2 impressions worth 0.6 in all; b: 3 impressions worth 0.6 in all. Each arm's
    // variance is blended with one observation of the pooled variance (0.0104), giving
    // standard errors of 0.0712 and 0.0503, and P(a > b) = 0.8743.
    $best = probability()->compute([
        'a' => new ArmStats(2, 2, 0.6, 0.20),
        'b' => new ArmStats(3, 3, 0.6, 0.14),
    ], RewardType::Numeric, 80000);

    expect($best['a'])->toEqualWithDelta(0.8743, 0.01)
        ->and($best['a'] + $best['b'])->toEqualWithDelta(1.0, 1e-9);
});

it('uses the data of a numeric variant from its first impression', function () {
    // a has one impression worth 0.5; its own mean is used, not the pooled one: P(a > b) = 0.9939.
    $best = probability()->compute([
        'a' => new ArmStats(1, 1, 0.5, 0.25),
        'b' => new ArmStats(4, 4, 0.8, 0.2),
    ], RewardType::Numeric, 80000);

    expect($best['a'])->toEqualWithDelta(0.9939, 0.005);
});

it('draws at least once', function () {
    $best = probability()->compute(['a' => binary(10, 5), 'b' => binary(10, 5)], RewardType::Binary, 0);

    expect(array_sum($best))->toBe(1.0);
});

it('answers in the order of the variant names', function () {
    $best = probability()->compute(['b' => binary(10, 5), 'a' => binary(10, 5)], RewardType::Binary, 10);

    expect(array_keys($best))->toBe(['a', 'b']);
});

it('ignores more rewards than impressions instead of failing', function () {
    $best = probability()->compute(['a' => binary(5, 9), 'b' => binary(5, 0)], RewardType::Binary, 2000);

    expect($best['a'])->toBeGreaterThan(0.95);
});

it('has nothing to say without variants', function () {
    expect(probability()->compute([], RewardType::Binary))->toBe([])
        ->and(probability()->compute([], RewardType::Numeric))->toBe([]);
});
