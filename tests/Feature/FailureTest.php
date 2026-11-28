<?php

use Forcada\Bandit\BanditServiceProvider;
use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Contracts\Learner;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\Stats\BufferedStatsStore;
use Forcada\Bandit\Trials\TrialStore;
use Illuminate\Support\Facades\Exceptions;

/**
 * A repository that cannot be read, as when the experiments table is unreachable.
 */
function brokenExperiments(): ExperimentRepository
{
    return new class implements ExperimentRepository
    {
        public function all(): array
        {
            throw new RuntimeException('experiments are down');
        }

        public function find(string $name): ?Experiment
        {
            throw new RuntimeException('experiments are down');
        }
    };
}

it('returns the fallback when the experiments cannot be read', function () {
    Exceptions::fake();
    $this->app->bind(ExperimentRepository::class, fn () => brokenExperiments());

    expect(Bandit::variant('hero', 'plain'))->toBe('plain');

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'experiments are down');
});

it('fails when the experiments cannot be read and there is no fallback', function () {
    Exceptions::fake();
    $this->app->bind(ExperimentRepository::class, fn () => brokenExperiments());

    Bandit::variant('hero');
})->throws(RuntimeException::class, 'experiments are down');

it('swallows a storage failure while counting an impression', function () {
    Exceptions::fake();
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->app->bind(TrialStore::class, fn () => throw new RuntimeException('trials are down'));

    $this->visit('/component')->assertOk()->assertSee('BBB');

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'trials are down');
    expect($this->stats('b')['impressions'])->toBe(0);
});

it('swallows a storage failure while counting a reward', function () {
    Exceptions::fake();
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->visit('/component', ['hero' => 'b']);
    $this->app->bind(StatsStore::class, fn () => throw new RuntimeException('stats are down'));

    $this->visit('/signup', ['hero' => 'b'])->assertOk()->assertSee('ok');

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'stats are down');
});

it('swallows a failure while counting a reported impression', function () {
    Exceptions::fake();
    $this->app->bind(SnapshotStore::class, fn () => throw new RuntimeException('snapshots are down'));

    $this->beacon([['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b']])->assertNoContent();

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'snapshots are down');
});

it('lists no assignments when the experiments cannot be read', function () {
    Exceptions::fake();
    $this->app->bind(ExperimentRepository::class, fn () => brokenExperiments());

    expect(Bandit::assignments())->toBe([]);
});

it('serves the control for a snapshot of a type it has no selector for', function () {
    Exceptions::fake();
    $this->app->make(SnapshotStore::class)->put(new Snapshot('hero', 'quantum', 1, 'a', []));

    $this->visit('/component')->assertOk()->assertSee('AAA');

    Exceptions::assertReported(fn (InvalidArgumentException $exception) => $exception->getMessage() === 'No selector for snapshot type [quantum].');
});

it('reports a failing buffer flush and lets the request finish', function () {
    Exceptions::fake();
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.flush' => 'request']);
    $this->app->bind(BufferedStatsStore::class, fn () => throw new RuntimeException('buffer is down'));

    $this->app->terminate();

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'buffer is down');
});

it('leaves a cached configuration as it is', function () {
    // What Laravel records at boot when it loaded the configuration from its cache file.
    $this->app->instance('config_loaded_from_cache', true);
    config(['bandit' => ['marker' => true]]);

    (new BanditServiceProvider($this->app))->register();

    expect(config('bandit'))->toBe(['marker' => true]);
});

it('shows the type of a snapshot it cannot describe', function () {
    $this->reconfigure(['bandit.policies.custom' => CustomTypeLearner::class]);
    Bandit::define('modelled', ['variants' => ['x', 'y'], 'goal' => 'g', 'policy' => 'custom']);

    $this->artisan('bandit:learn', ['experiment' => 'modelled'])
        ->expectsOutputToContain('modelled: quantum')
        ->assertSuccessful();
});

it('rejects a policy class that is neither a learner nor an allocator', function () {
    $this->reconfigure(['bandit.policies.wrong' => stdClass::class]);
    Bandit::define('modelled', ['variants' => ['x', 'y'], 'goal' => 'g', 'policy' => 'wrong']);

    $this->artisan('bandit:learn', ['experiment' => 'modelled']);
})->throws(InvalidArgumentException::class, 'must implement Learner or Allocator');

final class CustomTypeLearner implements Learner
{
    public function learn(Experiment $experiment, array $stats, int $version): Snapshot
    {
        return new Snapshot($experiment->name, 'quantum', $version, $experiment->control, []);
    }
}

it('survives a buffer interval of zero', function () {
    Exceptions::fake();
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.flush' => 'request', 'bandit.stats.buffer.interval' => 0]);
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $this->travelTo('2026-11-27 10:00:03');
    $this->visit('/component');
    $this->travelTo('2026-11-27 10:00:05');
    $this->visit('/variant');

    Exceptions::assertNothingReported();
    expect($this->stats('b')['impressions'])->toBe(1);
});

it('tries to flush once per interval, not once per request', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.flush' => 'request', 'bandit.stats.buffer.interval' => 10]);
    $flushes = 0;
    $this->app->bind(BufferedStatsStore::class, function () use (&$flushes) {
        $flushes++;

        throw new RuntimeException('counted');
    });
    Exceptions::fake();

    $this->travelTo('2026-11-27 10:00:03');
    $this->app->terminate();
    $this->app->terminate();
    $this->travelTo('2026-11-27 10:00:09');
    $this->app->terminate();
    $this->travelTo('2026-11-27 10:00:10');
    $this->app->terminate();

    expect($flushes)->toBe(2);
});

it('tries to flush every second with an interval of one second', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.flush' => 'request', 'bandit.stats.buffer.interval' => 1]);
    $flushes = 0;
    $this->app->bind(BufferedStatsStore::class, function () use (&$flushes) {
        $flushes++;

        throw new RuntimeException('counted');
    });
    Exceptions::fake();

    $this->travelTo('2026-11-27 10:00:04');
    $this->app->terminate();
    $this->travelTo('2026-11-27 10:00:05');
    $this->app->terminate();

    expect($flushes)->toBe(2);
});
