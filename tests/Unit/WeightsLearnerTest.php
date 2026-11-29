<?php

use Forcada\Bandit\Contracts\Allocator;
use Forcada\Bandit\Experiment;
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

it('learns each segment on its own, and everyone together', function () {
    $learner = new WeightsLearner(new ThompsonSampling(probability()), probability());
    $segmented = experiment(['segments' => ['device' => ['mobile', 'desktop']]]);

    $payload = $learner->learn($segmented, [
        'mobile' => ['a' => binary(3000, 300), 'b' => binary(3000, 100), 'c' => binary(3000, 100)],
        'desktop' => ['a' => binary(3000, 100), 'b' => binary(3000, 300), 'c' => binary(3000, 100)],
    ], 1)->payload;

    // Nobody was seen on any other device, so "other" follows everyone's weights.
    expect(array_keys($payload))->toBe(['*', 'mobile', 'desktop'])
        ->and($payload['mobile']['a']['weight'])->toBeGreaterThan(0.99)
        ->and($payload['desktop']['b']['weight'])->toBeGreaterThan(0.99)
        // Together a and b are level, 400 in 6,000 each, and c is behind.
        ->and($payload['*']['a']['weight'])->toEqualWithDelta(0.5, 0.05)
        ->and($payload['*']['b']['weight'])->toEqualWithDelta(0.5, 0.05)
        ->and($payload['*']['c']['weight'])->toBeLessThan(0.01);
});

it('gives a segment weights of its own from the first variant seen enough there', function () {
    $learner = new WeightsLearner(new ThompsonSampling(probability()), probability());
    $segmented = experiment(['segments' => ['device' => ['mobile', 'desktop']], 'rules' => ['min_impressions' => 100]]);

    $payload = $learner->learn($segmented, [
        'mobile' => ['a' => binary(99, 30), 'b' => binary(99, 1), 'c' => binary(99, 1)],
        'desktop' => ['a' => binary(100, 30), 'b' => binary(40, 1), 'c' => binary(40, 1)],
    ], 1)->payload;

    expect(array_keys($payload))->toBe(['*', 'desktop'])
        // b and c are short of impressions on desktop: an even share each at most.
        ->and($payload['desktop']['a']['weight'])->toBeGreaterThan(0.9)
        ->and($payload['desktop']['b']['weight'])->toBeLessThanOrEqual(1 / 3);
});

it('applies the rules to each segment on its own', function () {
    $learner = new WeightsLearner(new ThompsonSampling(probability()), probability());
    $segmented = experiment(['segments' => ['device' => ['mobile', 'desktop']], 'rules' => ['winner_above' => 0.95, 'retire_below' => 0.01]]);

    $payload = $learner->learn($segmented, [
        'mobile' => ['a' => binary(5000, 600), 'b' => binary(5000, 300), 'c' => binary(5000, 300)],
        'desktop' => ['a' => binary(5000, 300), 'b' => binary(5000, 600), 'c' => binary(5000, 590)],
    ], 1)->payload;

    expect(array_column($payload['mobile'], 'status'))->toBe(['winner', 'retired', 'retired'])
        ->and(array_column($payload['desktop'], 'status'))->toBe(['retired', 'active', 'active'])
        ->and(array_column($payload['*'], 'status'))->toBe(['active', 'active', 'active']);
});

it('counts results recorded under segments it no longer declares towards everyone', function () {
    $learner = new WeightsLearner(new ThompsonSampling(probability()), probability());

    $payload = $learner->learn(experiment(), [
        '*' => ['a' => binary(1000, 50), 'b' => binary(1000, 50), 'c' => binary(1000, 50)],
        'mobile' => ['b' => binary(4000, 800)],
        'tablet|es' => ['b' => binary(4000, 800), 'gone' => binary(9000, 9000)],
    ], 1)->payload;

    expect(array_keys($payload))->toBe(['*'])
        ->and(array_keys($payload['*']))->toBe(['a', 'b', 'c'])
        ->and($payload['*']['b']['weight'])->toBeGreaterThan(0.99);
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

it('applies no rules to a single variant', function () {
    $single = experiment(['variants' => ['a'], 'rules' => ['winner_above' => 0.5, 'retire_below' => 0.5]]);
    $entries = (new WeightsLearner(new ThompsonSampling(probability()), probability()))->learn($single, ['*' => ['a' => binary(500, 50)]], 1)->payload['*'];

    expect($entries)->toBe(['a' => ['weight' => 1.0, 'status' => 'active']]);
});

it('gives a retired variant nothing, however good its chances still are', function () {
    // c is retired by the floor although the allocator would still give it about a tenth.
    $entries = learn(['rules' => ['retire_below' => 0.2]], [
        'a' => binary(2000, 200), 'b' => binary(2000, 196), 'c' => binary(2000, 186),
    ]);

    expect($entries['c'])->toBe(['weight' => 0.0, 'status' => 'retired'])
        ->and($entries['a']['weight'] + $entries['b']['weight'])->toEqualWithDelta(1.0, 1e-5);
});

it('rounds the weights to six decimals', function () {
    $entries = learn([], ['a' => binary(10, 1), 'b' => binary(10, 1), 'c' => binary(10, 1)]);

    expect(array_column($entries, 'weight'))->toBe([0.333333, 0.333333, 0.333333]);
});

it('turns an allocator\'s answer into shares that add up to one', function (array $answer, array $expected) {
    $allocator = new class($answer) implements Allocator
    {
        public function __construct(private array $answer) {}

        public function allocate(array $arms, Experiment $experiment): array
        {
            return $this->answer;
        }
    };

    $entries = (new WeightsLearner($allocator, probability()))->learn(
        experiment(['variants' => ['a', 'b'], 'rules' => ['min_impressions' => 0]]),
        ['*' => ['a' => binary(500, 50), 'b' => binary(500, 50)]],
        1,
    )->payload['*'];

    expect(array_column($entries, 'weight'))->toBe($expected);
})->with([
    'unscaled' => [['a' => 2.0, 'b' => 6.0], [0.25, 0.75]],
    'all zero' => [['a' => 0.0, 'b' => 0.0], [0.5, 0.5]],
]);
