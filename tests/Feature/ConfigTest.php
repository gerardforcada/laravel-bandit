<?php

use Forcada\Bandit\BanditServiceProvider;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Facades\Bandit;
use Illuminate\Support\Facades\DB;

it('fills in settings a published config file does not have', function () {
    config(['bandit' => [
        'cookie' => ['name' => 'experiments'],
        'stats' => ['driver' => 'buffered', 'buffer' => ['interval' => 5]],
        'routes' => ['middleware' => []],
        'defaults' => ['rules' => ['winner_above' => 0.9]],
        'experiments' => ['definitions' => ['plan' => ['variants' => ['x', 'y'], 'goal' => 'purchase']]],
    ]]);

    (new BanditServiceProvider($this->app))->register();

    expect(config('bandit.cookie.name'))->toBe('experiments')
        ->and(config('bandit.cookie.trials'))->toBe('bandit_seen')
        ->and(config('bandit.cookie.visitor'))->toBe('bandit_vid')
        ->and(config('bandit.stats.driver'))->toBe('buffered')
        ->and(config('bandit.stats.buffer.interval'))->toBe(5)
        ->and(config('bandit.stats.buffer.flush'))->toBe('auto')
        ->and(config('bandit.routes.middleware'))->toBe([])
        ->and(config('bandit.routes.prefix'))->toBe('bandit')
        ->and(config('bandit.defaults.rules.winner_above'))->toBe(0.9)
        ->and(config('bandit.defaults.rules.min_impressions'))->toBe(100)
        ->and(config('bandit.experiments.driver'))->toBe('config')
        ->and(array_keys(config('bandit.experiments.definitions')))->toBe(['plan'])
        ->and(config('bandit.enabled'))->toBeTrue()
        ->and(array_keys(config('bandit.policies')))->toBe(['thompson', 'epsilon_greedy', 'ucb1', 'linucb']);
});

it('keeps the application values over the defaults', function () {
    $merged = BanditServiceProvider::fillIn(
        ['enabled' => true, 'list' => ['a', 'b'], 'map' => ['x' => 1, 'y' => ['z' => 2, 'w' => 3]], 'empty' => []],
        ['enabled' => false, 'list' => ['c'], 'map' => ['y' => ['z' => 9], 'new' => 5], 'empty' => ['k' => 'v'], 'extra' => 1],
    );

    expect($merged)->toBe([
        'enabled' => false,
        'list' => ['c'],
        'map' => ['x' => 1, 'y' => ['z' => 9, 'w' => 3], 'new' => 5],
        'empty' => ['k' => 'v'],
        'extra' => 1,
    ]);
});

it('runs with a config file that only defines experiments', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    config(['bandit' => ['experiments' => ['definitions' => config('bandit.experiments.definitions')], 'cache' => ['ttl' => 0]]]);
    (new BanditServiceProvider($this->app))->register();
    Bandit::clearResolvedInstances();

    $this->visit('/component')->assertSee('BBB');

    expect($this->stats('b')['impressions'])->toBe(1);
});

it('takes a setting that replaces a whole section', function () {
    expect(BanditServiceProvider::fillIn(['cookie' => ['name' => 'bandit'], 'routes' => ['prefix' => 'bandit']], ['cookie' => 'off', 'routes' => null]))
        ->toBe(['cookie' => 'off', 'routes' => null]);
});

it('adds a section the defaults do not have', function () {
    expect(BanditServiceProvider::fillIn(['enabled' => true], ['custom' => ['a' => 1]]))
        ->toBe(['enabled' => true, 'custom' => ['a' => 1]]);
});

it('publishes its config file', function () {
    $target = config_path('bandit.php');
    @unlink($target);

    try {
        $this->artisan('vendor:publish', ['--tag' => 'bandit-config'])->assertSuccessful();

        expect(file_get_contents($target))->toBe(file_get_contents(__DIR__.'/../../config/bandit.php'));
    } finally {
        @unlink($target);
    }
});

it('treats a bucket or flush interval below one second as one second', function () {
    $this->reconfigure([
        'bandit.stats.driver' => 'buffered',
        'bandit.stats.buffer.flush' => 'command',
        'bandit.stats.bucket' => 0,
        'bandit.stats.buffer.interval' => 0,
    ]);
    $this->travelTo('2026-11-27 10:00:03');

    $store = $this->app->make(StatsStore::class);
    $store->record('hero', '*', 'a', impressions: 2);
    $this->travelTo('2026-11-27 10:00:04');
    $store->flush();

    $row = DB::table('bandit_stats')->first();

    // One-second slots and one-second buckets: the results land in the second they happened.
    expect((int) $row->impressions)->toBe(2)
        ->and((int) $row->bucket)->toBe(strtotime('2026-11-27 10:00:03 UTC'));
});

it('flushes in slots of one second when told to', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.flush' => 'command', 'bandit.stats.buffer.interval' => 1]);
    $this->travelTo('2026-11-27 10:00:03');

    $store = $this->app->make(StatsStore::class);
    $store->record('hero', '*', 'a', impressions: 2);
    $this->travelTo('2026-11-27 10:00:04');
    $store->flush();

    // With two-second slots the slot holding 10:00:03 would still be open.
    expect((int) DB::table('bandit_stats')->sum('impressions'))->toBe(2);
});
