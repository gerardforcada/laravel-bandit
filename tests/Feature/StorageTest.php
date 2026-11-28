<?php

use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Models\Experiment as ExperimentModel;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\Stats\BufferedStatsStore;
use Forcada\Bandit\Stats\DatabaseStatsStore;
use Forcada\Bandit\Stats\StatsConfig;
use Forcada\Bandit\Trials\TrialStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('adds results up in time buckets', function () {
    $store = $this->app->make(StatsStore::class);
    $this->travelTo('2026-11-27 10:15:00');

    $store->record('hero', '*', 'a', impressions: 1);
    $store->record('hero', '*', 'a', impressions: 2, rewards: 1, rewardSum: 9.5, rewardSquares: 90.25);
    $this->travelTo('2026-11-27 11:05:00');
    $store->record('hero', '*', 'a', impressions: 4);
    $store->record('hero', '*', 'b', rewards: 1, rewardSum: 0.000015, rewardSquares: 0.000000000225);

    expect($store)->toBeInstanceOf(DatabaseStatsStore::class)
        ->and(DB::table('bandit_stats')->count())->toBe(3);

    $buckets = collect($store->buckets('hero'))->where('variant', 'a')->values();

    expect($buckets)->toHaveCount(2)
        ->and($buckets[0]->start)->toBe(strtotime('2026-11-27 10:00:00 UTC'))
        ->and($buckets[0]->stats->impressions)->toBe(3.0)
        ->and($buckets[0]->stats->rewards)->toBe(1.0)
        ->and($buckets[0]->stats->rewardSum)->toBe(9.5)
        ->and($buckets[0]->stats->rewardSquares)->toBe(90.25)
        ->and($buckets[1]->stats->impressions)->toBe(4.0);

    $small = collect($store->buckets('hero'))->firstWhere('variant', 'b');

    expect($small->stats->rewardSum)->toEqualWithDelta(0.000015, 1e-12);
});

it('reads only the buckets that reach into the requested period', function () {
    $store = $this->app->make(StatsStore::class);
    $now = strtotime('2026-11-27 10:30:00 UTC');

    $store->record('hero', '*', 'a', impressions: 1, at: $now - 3 * 3600);
    $store->record('hero', '*', 'a', impressions: 1, at: $now - 3600);
    $store->record('hero', '*', 'a', impressions: 1, at: $now);

    expect($store->buckets('hero', $now - 3600))->toHaveCount(2);
});

it('buffers results in the cache and writes them in batches', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.interval' => 10]);
    $store = $this->app->make(StatsStore::class);
    $this->travelTo('2026-11-27 10:00:03');

    $store->record('hero', '*', 'a', impressions: 1);
    $store->record('hero', '*', 'a', impressions: 1, rewards: 1, rewardSum: 12.345678, rewardSquares: 152.415765);
    $store->record('hero', '*', 'b', impressions: 5);
    $store->flush();

    expect($store)->toBeInstanceOf(BufferedStatsStore::class)
        ->and(DB::table('bandit_stats')->count())->toBe(0);

    $this->travelTo('2026-11-27 10:00:11');
    $store->record('hero', '*', 'a', impressions: 7);
    $store->flush();
    $store->flush();

    expect($this->stats('a'))->toBe(['impressions' => 2, 'rewards' => 1, 'reward_sum' => 12.345678])
        ->and($this->stats('b')['impressions'])->toBe(5);

    $this->travelTo('2026-11-27 10:00:25');
    $store->flush();

    expect($this->stats('a')['impressions'])->toBe(9);
});

it('keeps buffered results in the bucket they happened in', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered']);
    $store = $this->app->make(StatsStore::class);

    $this->travelTo('2026-11-27 10:59:58');
    $store->record('hero', '*', 'a', impressions: 1);
    $this->travelTo('2026-11-27 11:00:30');
    $store->flush();

    expect(DB::table('bandit_stats')->value('bucket'))->toBe(strtotime('2026-11-27 10:00:00 UTC'));
});

it('flushes the buffer as requests finish', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered']);
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $this->travelTo('2026-11-27 10:00:03');
    $this->visit('/component');
    $this->visit('/component', visitor: 'another-visitor-0001');

    expect($this->stats('b')['impressions'])->toBe(0);

    $this->travelTo('2026-11-27 10:00:14');
    $this->visit('/variant');

    expect($this->stats('b')['impressions'])->toBe(2);
});

it('does not touch the buffer after requests with another driver', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    Cache::spy();

    $this->app->terminate();

    Cache::shouldNotHaveReceived('store');
});

it('leaves flushing to a command when asked to', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.flush' => 'command']);
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $this->travelTo('2026-11-27 10:00:03');
    $this->visit('/component');
    $this->travelTo('2026-11-27 10:00:14');
    $this->visit('/variant');

    expect($this->stats('b')['impressions'])->toBe(0);

    $this->artisan('bandit:flush')->assertSuccessful();

    expect($this->stats('b')['impressions'])->toBe(1);
});

it('lets counters that are never flushed expire', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered']);
    $store = $this->app->make(StatsStore::class);

    $this->travelTo('2026-11-27 10:00:03');
    $store->record('hero', '*', 'a', impressions: 3);
    $store->record('hero', '*', 'a', impressions: 2);
    $key = 'bandit:buffer:'.intdiv(strtotime('2026-11-27 10:00:03 UTC'), 10).':hero:*:a:impressions';

    expect(Cache::get($key))->toBe(5);

    $this->travelTo('2026-11-27 10:59:00');

    expect(Cache::get($key))->toBe(5);

    $this->travelTo('2026-11-27 11:00:04');

    expect(Cache::get($key))->toBeNull();
});

it('counts in a store that does not create counters by itself', function () {
    config(['cache.stores.rows' => ['driver' => 'database', 'table' => 'cache', 'connection' => null]]);
    Schema::create('cache', function ($table) {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.store' => 'rows']);
    $store = $this->app->make(StatsStore::class);

    $this->travelTo('2026-11-27 10:00:03');
    $store->record('hero', '*', 'a', impressions: 3);
    $store->record('hero', '*', 'a', impressions: 2, rewards: 1);
    $this->travelTo('2026-11-27 10:00:14');
    $store->flush();

    expect($this->stats('a'))->toMatchArray(['impressions' => 5, 'rewards' => 1]);
});

it('recovers results buffered while nothing was flushing', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered']);
    $store = $this->app->make(StatsStore::class);

    $this->travelTo('2026-11-27 10:00:03');
    $store->record('hero', '*', 'a', impressions: 3);
    $this->travelTo('2026-11-27 10:50:00');
    $store->flush();

    expect($this->stats('a')['impressions'])->toBe(3);
});

it('rejects an unknown stats driver', function () {
    $this->reconfigure(['bandit.stats.driver' => 'nope']);
    $this->app->make(StatsStore::class);
})->throws(InvalidArgumentException::class);

it('stores snapshots in the database', function () {
    $store = $this->app->make(SnapshotStore::class);
    $snapshot = new Snapshot('hero', Snapshot::WEIGHTS, 7, 'a', ['*' => ['a' => ['weight' => 1.0, 'status' => 'active']]]);

    expect($store->get('hero'))->toBeNull();

    $store->put($snapshot);
    $store->put($snapshot);

    expect($store->get('hero'))->toEqual($snapshot)
        ->and(DB::table('bandit_snapshots')->count())->toBe(1);
});

it('reads snapshots through the cache for the configured time', function () {
    $this->reconfigure(['bandit.cache.ttl' => 30]);
    $store = $this->app->make(SnapshotStore::class);

    expect($store->get('hero'))->toBeNull();

    // Another node stores a snapshot: this one notices when its cache expires.
    DB::table('bandit_snapshots')->insert(['experiment' => 'hero', 'updated_at' => 1, 'snapshot' => json_encode(
        (new Snapshot('hero', Snapshot::WEIGHTS, 7, 'a', []))->toArray(),
    )]);

    DB::enableQueryLog();
    expect($store->get('hero'))->toBeNull()->and(DB::getQueryLog())->toBeEmpty();

    $this->travel(31)->seconds();

    expect($store->get('hero')?->version)->toBe(7);

    DB::flushQueryLog();
    expect($store->get('hero')?->version)->toBe(7)->and(DB::getQueryLog())->toBeEmpty();
});

it('drops its own cached snapshot when it stores a new one', function () {
    $this->reconfigure(['bandit.cache.ttl' => 30]);
    $store = $this->app->make(SnapshotStore::class);

    $store->put(new Snapshot('hero', Snapshot::WEIGHTS, 1, 'a', []));
    expect($store->get('hero')->version)->toBe(1);

    $store->put(new Snapshot('hero', Snapshot::WEIGHTS, 2, 'a', []));
    expect($store->get('hero')->version)->toBe(2);
});

it('uses the configured cache stores', function () {
    config(['cache.stores.trials' => ['driver' => 'array'], 'cache.stores.local' => ['driver' => 'array']]);
    $this->reconfigure(['bandit.trials.store' => 'trials', 'bandit.cache.store' => 'local', 'bandit.cache.ttl' => 30]);
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $this->visit('/component');

    expect(Cache::store('trials')->get('bandit:trial:hero:'.sha1(self::VISITOR)))->toBeArray()
        ->and(Cache::store('local')->get('bandit:snapshot:hero'))->toBeArray()
        ->and(Cache::store('array')->get('bandit:snapshot:hero'))->toBeNull();
});

it('chooses the stats driver and who flushes from the cache store in use', function (?string $store, string $driver, string $flush) {
    config([
        'cache.stores.fast' => ['driver' => 'redis'],
        'cache.stores.cached' => ['driver' => 'memcached'],
        'cache.stores.local' => ['driver' => 'apc'],
        'cache.stores.worker' => ['driver' => 'octane'],
        'cache.stores.rows' => ['driver' => 'database'],
        'cache.stores.files' => ['driver' => 'file'],
        'bandit.stats.driver' => 'auto',
        'bandit.stats.buffer.flush' => 'auto',
        'bandit.stats.buffer.store' => $store,
    ]);

    expect(StatsConfig::driver(config()))->toBe($driver)
        ->and(StatsConfig::flush(config()))->toBe($flush);
})->with([
    'redis' => ['fast', 'buffered', 'command'],
    'memcached' => ['cached', 'buffered', 'command'],
    'apc' => ['local', 'buffered', 'request'],
    'octane' => ['worker', 'buffered', 'request'],
    'database' => ['rows', 'database', 'command'],
    'file' => ['files', 'database', 'command'],
    'the default store' => [null, 'database', 'request'],
    'an unknown store' => ['nope', 'database', 'command'],
]);

it('keeps an explicit stats driver and flush mode', function () {
    config(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.flush' => 'command']);

    expect(StatsConfig::driver(config()))->toBe('buffered')
        ->and(StatsConfig::flush(config()))->toBe('command');
});

it('counts straight into the database with the default settings and cache store', function () {
    expect(config('bandit.stats.driver'))->toBe('auto')
        ->and($this->app->make(StatsStore::class))->toBeInstanceOf(DatabaseStatsStore::class);
});

it('opens a trial when the one it lost the race to has just ended', function () {
    // The add fails because a trial exists, and by the time it is read it has expired.
    $cache = Mockery::mock(Repository::class);
    $cache->shouldReceive('add')->once()->andReturnFalse();
    $cache->shouldReceive('get')->once()->andReturnNull();
    $cache->shouldReceive('put')->once()->withArgs(fn ($key, $data, $ttl) => $data['variant'] === 'b' && $ttl === 600)->andReturnTrue();
    $experiment = Experiment::fromArray('hero', ['variants' => ['a', 'b'], 'goal' => 'g', 'attribution_window' => 600]);

    [$trial, $opened] = (new TrialStore($cache))->open($experiment, 'visitor', 'b', '*');

    expect($opened)->toBeTrue()->and($trial->variant)->toBe('b');
});

it('keeps trials and their rewards apart by experiment and visitor', function () {
    $trials = $this->app->make(TrialStore::class);
    $hero = Experiment::fromArray('hero', ['variants' => ['a', 'b'], 'goal' => 'g']);
    $plan = Experiment::fromArray('plan', ['variants' => ['a', 'b'], 'goal' => 'g']);
    $this->travelTo('2026-11-27 10:00:00');

    [$first, $opened] = $trials->open($hero, 'one', 'a', '*');
    [, $again] = $trials->open($hero, 'one', 'a', '*');
    [, $other] = $trials->open($hero, 'two', 'a', '*');
    [, $elsewhere] = $trials->open($plan, 'one', 'a', '*');

    expect([$opened, $again, $other, $elsewhere])->toBe([true, false, true, true])
        ->and($first->startedAt)->toBe(strtotime('2026-11-27 10:00:00 UTC'))
        ->and($first->segment)->toBe('*')
        ->and($trials->current($hero, 'one'))->toEqual($first)
        ->and($trials->current($hero, 'nobody'))->toBeNull()
        ->and($trials->convert($hero, 'one', $first))->toBeTrue()
        ->and($trials->convert($hero, 'one', $first))->toBeFalse()
        ->and($trials->convert($hero, 'two', $first))->toBeTrue()
        ->and($trials->convert($plan, 'one', $first))->toBeTrue();
});

it('keeps a trial open for the attribution window and not a second longer', function () {
    $trials = $this->app->make(TrialStore::class);
    $hero = Experiment::fromArray('hero', ['variants' => ['a', 'b'], 'goal' => 'g', 'attribution_window' => 600]);
    $this->travelTo('2026-11-27 10:00:00');
    $trials->open($hero, 'one', 'a', '*');

    $this->travelTo('2026-11-27 10:09:59');
    expect($trials->current($hero, 'one'))->not->toBeNull();

    $this->travelTo('2026-11-27 10:10:00');
    expect($trials->current($hero, 'one'))->toBeNull();
});

it('keeps its tables on the configured connection', function () {
    config(['database.connections.secondary' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $this->reconfigure(['bandit.connection' => 'secondary', 'bandit.experiments.driver' => 'database']);
    (require __DIR__.'/../../database/migrations/2026_01_01_000000_create_bandit_tables.php')->up();

    ExperimentModel::create(['name' => 'plan', 'definition' => ['variants' => ['x', 'y'], 'goal' => 'signup']]);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'plan', control: 'x');
    $this->app['router']->middleware('web')->get('/plan', fn () => Bandit::shows('plan', 'y') ? 'y' : 'x');

    $this->visit('/plan')->assertContent('y');

    $secondary = DB::connection('secondary');

    expect((new ExperimentModel)->getConnectionName())->toBe('secondary')
        ->and($secondary->table('bandit_experiments')->count())->toBe(1)
        ->and($secondary->table('bandit_snapshots')->count())->toBe(1)
        ->and((int) $secondary->table('bandit_stats')->sum('impressions'))->toBe(1)
        ->and(DB::table('bandit_experiments')->count())->toBe(0)
        ->and(DB::table('bandit_snapshots')->count())->toBe(0)
        ->and(DB::table('bandit_stats')->count())->toBe(0);

    (require __DIR__.'/../../database/migrations/2026_01_01_000000_create_bandit_tables.php')->down();

    expect($secondary->getSchemaBuilder()->hasTable('bandit_stats'))->toBeFalse()
        ->and($secondary->getSchemaBuilder()->hasTable('bandit_snapshots'))->toBeFalse()
        ->and($secondary->getSchemaBuilder()->hasTable('bandit_experiments'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasTable('bandit_stats'))->toBeTrue();
});

it('uses the application connection unless told otherwise', function () {
    expect((new ExperimentModel)->getConnectionName())->toBeNull();
});
