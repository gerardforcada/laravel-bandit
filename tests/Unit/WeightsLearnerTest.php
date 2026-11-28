<?php

use Forcada\Bandit\Policies\ThompsonSampling;
use Forcada\Bandit\Policies\Ucb1;
use Forcada\Bandit\Policies\WeightsLearner;
use Forcada\Bandit\Snapshot;

use function Forcada\Bandit\Tests\Unit\binary;
use function Forcada\Bandit\Tests\Unit\experiment;
use function Forcada\Bandit\Tests\Unit\probability;

function learn(array $definition, array $arms): array
{
    $learner = new WeightsLearner(new ThompsonSampling(probability()), probability(7));

    return $learner->learn(experiment($definition), ['*' => $arms], 123)->payload['*'];
}

it('produces a weights snapshot covering every variant', function () {
    $learner = new WeightsLearner(new ThompsonSampling(probability()), probability());
    $snapshot = $learner->learn(experiment(), [], 123);

    expect($snapshot->type)->toBe(Snapshot::WEIGHTS)
        ->and($snapshot->version)->toBe(123)
        ->and($snapshot->control)->toBe('a')
        ->and(array_keys($snapshot->payload['*']))->toBe(['a', 'b', 'c'])
        ->and(array_sum(array_column($snapshot->payload['*'], 'weight')))->toEqualWithDelta(1.0, 1e-5);

    foreach ($snapshot->payload['*'] as $entry) {
        expect($entry['status'])->toBe('active')->and($entry['weight'])->toEqualWithDelta(1 / 3, 0.03);
    }
});

it('applies no rules unless asked', function () {
    $entries = learn([], ['a' => binary(5000, 100), 'b' => binary(5000, 600), 'c' => binary(5000, 90)]);

    expect(array_column($entries, 'status'))->toBe(['active', 'active', 'active']);
});

it('retires variants unlikely to be the best', function () {
    $entries = learn(['rules' => ['retire_below' => 0.01]], [
        'a' => binary(5000, 250), 'b' => binary(5000, 260), 'c' => binary(5000, 90),
    ]);

    expect($entries['c'])->toBe(['weight' => 0.0, 'status' => 'retired'])
        ->and($entries['a']['status'])->toBe('active')
        ->and($entries['b']['status'])->toBe('active')
        ->and($entries['a']['weight'] + $entries['b']['weight'])->toEqualWithDelta(1.0, 1e-5);
});

it('does not judge a variant before its minimum impressions', function () {
    $entries = learn(['rules' => ['retire_below' => 0.05, 'min_impressions' => 100]], [
        'a' => binary(5000, 500), 'b' => binary(5000, 480), 'c' => binary(99, 0),
    ]);

    expect($entries['c']['status'])->toBe('active');
});

it('declares a winner and retires the rest', function () {
    $entries = learn(['rules' => ['winner_above' => 0.95]], [
        'a' => binary(5000, 250), 'b' => binary(5000, 400), 'c' => binary(5000, 240),
    ]);

    expect($entries)->toBe([
        'a' => ['weight' => 0.0, 'status' => 'retired'],
        'b' => ['weight' => 1.0, 'status' => 'winner'],
        'c' => ['weight' => 0.0, 'status' => 'retired'],
    ]);
});

it('declares no winner while a variant is still short of impressions', function () {
    // b is all but certain to be the best, yet c is one impression short of being judged.
    $entries = learn(['rules' => ['winner_above' => 0.95, 'min_impressions' => 100]], [
        'a' => binary(5000, 250), 'b' => binary(5000, 400), 'c' => binary(99, 0),
    ]);

    expect(array_column($entries, 'status'))->toBe(['active', 'active', 'active']);
});

it('declares the winner as soon as every variant has its minimum impressions', function () {
    $entries = learn(['rules' => ['winner_above' => 0.95, 'min_impressions' => 100]], [
        'a' => binary(5000, 250), 'b' => binary(5000, 400), 'c' => binary(100, 0),
    ]);

    expect(array_column($entries, 'status'))->toBe(['retired', 'winner', 'retired']);
});

it('declares no winner while nobody is clearly ahead', function () {
    $entries = learn(['rules' => ['winner_above' => 0.95]], [
        'a' => binary(5000, 400), 'b' => binary(5000, 405), 'c' => binary(5000, 398),
    ]);

    expect(array_column($entries, 'status'))->toBe(['active', 'active', 'active']);
});

it('retires a variant from the impression that completes its minimum', function () {
    $entries = learn(['rules' => ['retire_below' => 0.05, 'min_impressions' => 100]], [
        'a' => binary(5000, 500), 'b' => binary(5000, 480), 'c' => binary(100, 0),
    ]);

    expect($entries['c'])->toBe(['weight' => 0.0, 'status' => 'retired']);
});

it('judges with as many draws as the experiment asks for', function () {
    $arms = ['a' => binary(5000, 400), 'b' => binary(5000, 400), 'c' => binary(5000, 400)];

    // Three equal variants are each the best about a third of the time: none is retired.
    $many = learn(['rules' => ['retire_below' => 0.2]], $arms);
    // A single draw crowns one and gives the others no chance at all.
    $one = learn(['rules' => ['retire_below' => 0.2], 'options' => ['draws' => 1]], $arms);

    expect(array_count_values(array_column($many, 'status')))->toBe(['active' => 3])
        ->and(array_count_values(array_column($one, 'status')))->toEqualCanonicalizing(['active' => 1, 'retired' => 2]);
});

it('ignores retired variants when checking a winner is ready', function () {
    $entries = learn(['rules' => ['winner_above' => 0.95, 'retire_below' => 0.01, 'min_impressions' => 100]], [
        'a' => binary(5000, 250), 'b' => binary(5000, 400), 'c' => binary(5000, 100),
    ]);

    expect($entries['b']['status'])->toBe('winner');
});

it('never retires the leading variant', function () {
    $entries = learn(['variants' => ['a', 'b'], 'rules' => ['retire_below' => 0.9, 'min_impressions' => 1]], [
        'a' => binary(100, 10), 'b' => binary(100, 10),
    ]);

    expect(array_count_values(array_column($entries, 'status'))['active'])->toBe(1)
        ->and(array_sum(array_column($entries, 'weight')))->toEqualWithDelta(1.0, 1e-9);
});

it('learns each segment on its own', function () {
    $learner = new WeightsLearner(new ThompsonSampling(probability()), probability());

    $payload = $learner->learn(experiment(), [
        'mobile' => ['a' => binary(3000, 300), 'b' => binary(3000, 100), 'c' => binary(3000, 100)],
        'desktop' => ['a' => binary(3000, 100), 'b' => binary(3000, 300), 'c' => binary(3000, 100)],
    ], 1)->payload;

    expect(array_keys($payload))->toEqualCanonicalizing(['*', 'mobile', 'desktop'])
        ->and($payload['mobile']['a']['weight'])->toBeGreaterThan(0.99)
        ->and($payload['desktop']['b']['weight'])->toBeGreaterThan(0.99);
});

it('holds a variant without data to an even share', function () {
    // Against conversion rates of a few percent, a variant nothing is known about looks
    // like the best by far. It gets its even share and no more.
    $entries = learn([], ['a' => binary(5000, 150), 'b' => binary(5000, 250), 'c' => binary(0, 0)]);

    expect($entries['c']['weight'])->toEqualWithDelta(1 / 3, 1e-6)
        ->and($entries['b']['weight'])->toBeGreaterThan(0.6)
        ->and(array_sum(array_column($entries, 'weight')))->toEqualWithDelta(1.0, 1e-5);
});

it('lets a variant take its full share once it has enough impressions', function () {
    $entries = learn(['rules' => ['min_impressions' => 100]], ['a' => binary(5000, 150), 'b' => binary(5000, 150), 'c' => binary(100, 30)]);

    expect($entries['c']['weight'])->toBeGreaterThan(0.99);
});

it('splits evenly while every variant is short of impressions', function () {
    $entries = learn([], ['a' => binary(50, 1), 'b' => binary(50, 20), 'c' => binary(50, 2)]);

    expect(array_column($entries, 'weight'))->each->toEqualWithDelta(1 / 3, 1e-6);
});

it('gives what a held variant loses to the others in proportion', function () {
    $learner = new WeightsLearner(new Ucb1, probability());

    // UCB1 alone would send everything to the untried variant.
    $entries = $learner->learn(experiment(), ['*' => ['a' => binary(5000, 500), 'b' => binary(5000, 100), 'c' => binary(0, 0)]], 1)->payload['*'];

    expect($entries['c']['weight'])->toEqualWithDelta(1 / 3, 1e-6)
        ->and($entries['a']['weight'] + $entries['b']['weight'])->toEqualWithDelta(2 / 3, 1e-6);
});

it('does not hold back a variant that is under its even share', function () {
    $entries = learn([], ['a' => binary(5000, 500), 'b' => binary(5000, 480), 'c' => binary(40, 0)]);

    expect($entries['c']['weight'])->toBeLessThan(1 / 3)
        ->and(array_sum(array_column($entries, 'weight')))->toEqualWithDelta(1.0, 1e-5);
});

it('retires nobody with a floor of zero', function () {
    // With a single draw every variant but one has no chance at all: exactly zero.
    $entries = learn(['rules' => ['retire_below' => 0.0], 'options' => ['draws' => 1]], [
        'a' => binary(5000, 400), 'b' => binary(5000, 400), 'c' => binary(5000, 400),
    ]);

    expect(array_column($entries, 'status'))->toBe(['active', 'active', 'active']);
});

it('declares a winner whose probability exactly reaches the threshold', function () {
    // A single draw makes one variant certain: exactly one.
    $entries = learn(['rules' => ['winner_above' => 1.0], 'options' => ['draws' => 1]], [
        'a' => binary(5000, 400), 'b' => binary(5000, 400), 'c' => binary(5000, 400),
    ]);

    expect(array_count_values(array_column($entries, 'status')))->toEqualCanonicalizing(['winner' => 1, 'retired' => 2]);
});
