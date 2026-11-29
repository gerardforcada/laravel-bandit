<?php

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\RewardType;
use Forcada\Bandit\Stats\ArrayStatsStore;
use Forcada\Bandit\Stats\StatsAggregator;

use function Forcada\Bandit\Tests\Unit\experiment;

beforeEach(function () {
    $this->now = 1_800_000_000;
    $this->store = new ArrayStatsStore(3600);
    $this->aggregator = new StatsAggregator($this->store);
});

it('adds buckets up per segment and variant', function () {
    $this->store->record('hero', '*', 'a', impressions: 10, at: $this->now - 7200);
    $this->store->record('hero', '*', 'a', impressions: 5, rewards: 2, rewardSum: 2.0, rewardSquares: 2.0, at: $this->now);
    $this->store->record('hero', '*', 'b', impressions: 3, at: $this->now);
    $this->store->record('other', '*', 'a', impressions: 99, at: $this->now);

    $stats = $this->aggregator->aggregate(experiment(), $this->now);

    expect($stats['*']['a']->impressions)->toBe(15.0)
        ->and($stats['*']['a']->rewards)->toBe(2.0)
        ->and($stats['*']['b']->impressions)->toBe(3.0);
});

it('halves results every half-life', function () {
    $bucket = intdiv($this->now, 3600) * 3600;
    $this->store->record('hero', '*', 'a', impressions: 100, rewards: 40, at: $bucket);
    $this->store->record('hero', '*', 'a', impressions: 100, rewards: 40, at: $bucket - 3600);
    $this->store->record('hero', '*', 'a', impressions: 100, rewards: 40, at: $bucket - 7200);

    $stats = $this->aggregator->aggregate(experiment(['decay' => ['half_life' => 3600]]), $bucket);

    expect($stats['*']['a']->impressions)->toEqualWithDelta(175.0, 1e-9)
        ->and($stats['*']['a']->rewards)->toEqualWithDelta(70.0, 1e-9);
});

it('ignores results older than the window', function () {
    $bucket = intdiv($this->now, 3600) * 3600;
    $this->store->record('hero', '*', 'a', impressions: 1, at: $bucket);
    $this->store->record('hero', '*', 'a', impressions: 10, at: $bucket - 3600);
    $this->store->record('hero', '*', 'a', impressions: 100, at: $bucket - 3 * 3600);

    $stats = $this->aggregator->aggregate(experiment(['decay' => ['window' => 7200]]), $bucket);

    expect($stats['*']['a']->impressions)->toBe(11.0);
});

it('has no mean and no variance without impressions', function () {
    $empty = new ArmStats;

    expect($empty->mean(RewardType::Binary))->toBe(0.0)
        ->and($empty->mean(RewardType::Numeric))->toBe(0.0)
        ->and($empty->variance())->toBe(0.0);
});

it('computes the mean and variance of the reward per impression', function () {
    // Four impressions rewarded 0, 0, 10 and 30.
    $arm = new ArmStats(4, 2, 40, 1000);

    expect($arm->mean(RewardType::Binary))->toBe(0.5)
        ->and($arm->mean(RewardType::Numeric))->toBe(10.0)
        ->and($arm->variance())->toBe(150.0);
});

it('never reports a negative variance from rounding', function () {
    expect((new ArmStats(3, 3, 0.3, 0.03 - 1e-12))->variance())->toBe(0.0);
});

it('has a mean from the first impression', function () {
    $arm = new ArmStats(1, 1, 7.0, 49.0);

    expect($arm->mean(RewardType::Binary))->toBe(1.0)
        ->and($arm->mean(RewardType::Numeric))->toBe(7.0)
        ->and($arm->variance())->toBe(0.0);

    expect((new ArmStats(0.5, 0.25, 2.0, 16.0))->mean(RewardType::Numeric))->toBe(4.0)
        ->and((new ArmStats(0.5, 0.25, 2.0, 16.0))->variance())->toBe(16.0);
});

it('adds results up with a weight', function () {
    $sum = (new ArmStats(10, 2, 20, 200))->plus(new ArmStats(4, 2, 8, 40), 0.5);

    expect([$sum->impressions, $sum->rewards, $sum->rewardSum, $sum->rewardSquares])->toBe([12.0, 3.0, 24.0, 220.0]);
});

it('counts the age of a bucket from its start and never as negative', function () {
    $bucket = intdiv($this->now, 3600) * 3600;
    $this->store->record('hero', '*', 'a', impressions: 100, at: $bucket + 3600);
    $this->store->record('hero', '*', 'a', impressions: 100, at: $bucket - 1800);

    // The first bucket starts in the future of "now": it counts whole. The second one
    // started a whole hour ago, however late in it the results came.
    $stats = $this->aggregator->aggregate(experiment(['decay' => ['half_life' => 3600]]), $bucket);

    expect($stats['*']['a']->impressions)->toEqualWithDelta(150.0, 1e-9);
});

it('keeps hour-long buckets in memory by default', function () {
    $store = new ArrayStatsStore;
    $hour = intdiv($this->now, 3600) * 3600;

    $store->record('hero', '*', 'a', impressions: 1, at: $hour);
    $store->record('hero', '*', 'a', impressions: 1, at: $hour + 3599);
    $store->record('hero', '*', 'a', impressions: 1, at: $hour + 3600);

    expect(array_map(fn ($bucket) => [$bucket->start, $bucket->stats->impressions], $store->buckets('hero')))
        ->toBe([[$hour, 2.0], [$hour + 3600, 1.0]]);
});
