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

it('ucb1 adds the square root of two times the log of all impressions over the variant\'s own', function () {
    // With 1,100 impressions in all, the bound adds 0.1183 to a and 0.3742 to b.
    $weights = (new Ucb1)->allocate(['a' => binary(1000, 220), 'b' => binary(100, 0)], experiment());

    expect($weights)->toEqual(['a' => 0.0, 'b' => 1.0]);

    $weights = (new Ucb1)->allocate(['a' => binary(1000, 280), 'b' => binary(100, 0)], experiment());

    expect($weights)->toEqual(['a' => 1.0, 'b' => 0.0]);
});

it('ucb1 scales numeric means by the highest one before adding the bound', function () {
    $arms = fn (float $b) => [
        'a' => numeric(1000, array_fill(0, 1000, 1.5)),
        'b' => numeric(100, array_fill(0, 100, $b)),
    ];
    $numeric = experiment(['reward' => 'numeric']);

    // 1.5 and 1.155 become 1 and 0.77: the bound then lifts b over a. Unscaled, a would win.
    expect((new Ucb1)->allocate($arms(1.155), $numeric))->toEqual(['a' => 0.0, 'b' => 1.0])
        // 1.5 and 1.05 become 1 and 0.7: the bound is not enough.
        ->and((new Ucb1)->allocate($arms(1.05), $numeric))->toEqual(['a' => 1.0, 'b' => 0.0]);
});

it('ucb1 counts a variant as tried from its first whole impression', function () {
    $weights = (new Ucb1)->allocate(['a' => binary(1, 1), 'b' => binary(1, 0), 'c' => binary(500, 50)], experiment());

    expect($weights)->toEqual(['a' => 1.0, 'b' => 0.0, 'c' => 0.0]);

    // Half an impression, as decay leaves it, still counts as untried.
    $weights = (new Ucb1)->allocate(['a' => new ArmStats(0.5), 'b' => binary(1, 1), 'c' => binary(500, 50)], experiment());

    expect($weights)->toEqual(['a' => 1.0, 'b' => 0.0, 'c' => 0.0]);
});

it('epsilon greedy assumes an even chance for a variant without data', function () {
    // Nothing known is taken as 1 in 2; b has shown 5 in 12 once smoothed.
    $weights = (new EpsilonGreedy)->allocate(['a' => new ArmStats, 'b' => binary(10, 4)], experiment(['options' => ['epsilon' => 0.2]]));

    expect($weights['a'])->toEqualWithDelta(0.9, 1e-9)->and($weights['b'])->toEqualWithDelta(0.1, 1e-9);
});

it('epsilon greedy smooths with one success and one failure', function () {
    // 3 in 4 smoothed is 4 in 6 = 0.667; 7 in 10 smoothed is 8 in 12 = 0.667 too: a tie.
    $weights = (new EpsilonGreedy)->allocate(['a' => binary(4, 3), 'b' => binary(10, 7)], experiment(['options' => ['epsilon' => 0.0]]));

    expect($weights)->toEqual(['a' => 0.5, 'b' => 0.5]);
});

it('epsilon greedy keeps epsilon between zero and one', function (mixed $epsilon, array $expected) use ($arms) {
    $weights = (new EpsilonGreedy)->allocate($arms(), experiment(['options' => ['epsilon' => $epsilon]]));

    expect($weights['a'])->toEqualWithDelta($expected[0], 1e-9)
        ->and($weights['b'])->toEqualWithDelta($expected[1], 1e-9)
        ->and($weights['c'])->toEqualWithDelta($expected[2], 1e-9);
})->with([
    'above one' => [5, [1 / 3, 1 / 3, 1 / 3]],
    'below zero' => [-1, [0.0, 1.0, 0.0]],
    'as a string' => ['0.3', [0.1, 0.8, 0.1]],
]);

it('epsilon greedy uses the plain mean for numeric rewards', function () {
    $weights = (new EpsilonGreedy)->allocate([
        'a' => numeric(10, [50.0]),
        'b' => numeric(10, [20.0, 20.0, 20.0]),
    ], experiment(['reward' => 'numeric', 'options' => ['epsilon' => 0.0]]));

    // 5.0 per impression against 6.0.
    expect($weights)->toEqual(['a' => 0.0, 'b' => 1.0]);
});

it('thompson sampling draws as many times as asked', function () {
    // A single draw can only say all or nothing.
    $weights = (new ThompsonSampling(probability()))->allocate(['a' => binary(10, 5), 'b' => binary(10, 5)], experiment(['options' => ['draws' => 1]]));

    expect(array_values($weights))->toEqualCanonicalizing([0.0, 1.0]);
});
