<?php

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
