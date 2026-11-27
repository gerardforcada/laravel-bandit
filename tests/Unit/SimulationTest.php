<?php

use Forcada\Bandit\Context;
use Forcada\Bandit\Contracts\Allocator;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Policies\EpsilonGreedy;
use Forcada\Bandit\Policies\ThompsonSampling;
use Forcada\Bandit\Policies\Ucb1;
use Forcada\Bandit\Policies\WeightsLearner;
use Forcada\Bandit\Selectors\WeightedSelector;
use Forcada\Bandit\Stats\ArrayStatsStore;
use Forcada\Bandit\Stats\StatsAggregator;

use function Forcada\Bandit\Tests\Unit\experiment;
use function Forcada\Bandit\Tests\Unit\probability;
use function Forcada\Bandit\Tests\Unit\sampler;

/**
 * Run the whole loop against visitors who convert at fixed true rates: learn, serve a
 * batch of visitors from the snapshot, record what they did, repeat.
 *
 * @param  array<string, float>  $rates
 * @return array{impressions: array<string, float>, weights: array<string, float>}
 */
function simulate(Allocator $allocator, Experiment $experiment, array $rates, int $rounds = 40, int $visitors = 500, ?callable $ratesAt = null): array
{
    $store = new ArrayStatsStore(3600);
    $aggregator = new StatsAggregator($store);
    $learner = new WeightsLearner($allocator, probability(3));
    $selector = new WeightedSelector;
    $random = sampler(11);
    $now = 1_800_000_000;
    $snapshot = null;

    for ($round = 0; $round < $rounds; $round++) {
        $time = $now + $round * 3600;
        $snapshot = $learner->learn($experiment, $aggregator->aggregate($experiment, $time), $time);
        $current = $ratesAt ? $ratesAt($round) : $rates;

        for ($visitor = 0; $visitor < $visitors; $visitor++) {
            $variant = $selector->select($snapshot, $experiment, new Context, $random->uniform());
            $converted = $random->uniform() < $current[$variant];
            $store->record('hero', '*', $variant, impressions: 1, rewards: (int) $converted, rewardSum: (float) $converted, rewardSquares: (float) $converted, at: $time);
        }
    }

    $totals = $aggregator->aggregate(Experiment::fromArray('hero', ['variants' => $experiment->variants, 'goal' => 'signup']), $now + $rounds * 3600);

    return [
        'impressions' => array_map(fn ($arm) => $arm->impressions, $totals['*']),
        'weights' => array_map(fn ($entry) => $entry['weight'], $snapshot->payload['*']),
    ];
}

$rates = ['a' => 0.05, 'b' => 0.10, 'c' => 0.02];

it('thompson sampling converges on the best variant', function () use ($rates) {
    $result = simulate(new ThompsonSampling(probability()), experiment(), $rates);

    expect($result['weights']['b'])->toBeGreaterThan(0.95)
        ->and($result['impressions']['b'])->toBeGreaterThan(0.8 * array_sum($result['impressions']));
});

it('epsilon greedy converges on the best variant', function () use ($rates) {
    $result = simulate(new EpsilonGreedy, experiment(), $rates);

    expect($result['weights']['b'])->toEqualWithDelta(0.9 + 0.1 / 3, 1e-6)
        ->and($result['impressions']['b'])->toBeGreaterThan(0.75 * array_sum($result['impressions']));
});

it('ucb1 converges on the best variant', function () use ($rates) {
    $result = simulate(new Ucb1, experiment(), $rates, rounds: 80);

    expect($result['impressions']['b'])->toBeGreaterThan(0.6 * array_sum($result['impressions']));
});

it('promotes to a declared winner', function () use ($rates) {
    $result = simulate(new ThompsonSampling(probability()), experiment(['rules' => ['winner_above' => 0.99, 'retire_below' => 0.005]]), $rates);

    expect($result['weights'])->toEqual(['a' => 0.0, 'b' => 1.0, 'c' => 0.0]);
});

it('follows a change of best variant when results decay', function () {
    $before = ['a' => 0.10, 'b' => 0.04, 'c' => 0.04];
    $after = ['a' => 0.02, 'b' => 0.10, 'c' => 0.04];
    $ratesAt = fn (int $round) => $round < 30 ? $before : $after;

    $decaying = simulate(new ThompsonSampling(probability()), experiment(['decay' => ['half_life' => 4 * 3600]]), $before, rounds: 80, ratesAt: $ratesAt);

    expect($decaying['weights']['b'])->toBeGreaterThan(0.9);
});
