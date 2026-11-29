<?php

use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Facades\Bandit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Signals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;

it('learns every experiment', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase', 'rules' => ['winner_above' => 0.95]]);
    $stats = $this->app->make(StatsStore::class);
    $stats->record('pricing', '*', 'x', impressions: 4000, rewards: 100, rewardSum: 100, rewardSquares: 100);
    $stats->record('pricing', '*', 'y', impressions: 4000, rewards: 400, rewardSum: 400, rewardSquares: 400);

    $this->artisan('bandit:learn')
        ->expectsOutputToContain('hero: a 3')
        ->expectsOutputToContain('pricing: x 0.0% (retired), y 100.0% (winner)')
        ->assertSuccessful();

    $snapshots = $this->app->make(SnapshotStore::class);

    expect($snapshots->get('hero')->payload['*'])->toHaveKeys(['a', 'b', 'c'])
        ->and($snapshots->get('pricing')->payload['*']['y'])->toBe(['weight' => 1.0, 'status' => 'winner']);
});

it('learns a single experiment', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase']);

    $this->artisan('bandit:learn', ['experiment' => 'pricing'])->assertSuccessful();

    expect($this->app->make(SnapshotStore::class)->get('pricing'))->not->toBeNull()
        ->and($this->app->make(SnapshotStore::class)->get('hero'))->toBeNull();
});

it('flushes the buffer before learning', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered']);
    $stats = $this->app->make(StatsStore::class);

    $this->travelTo('2026-11-27 10:00:03');
    $stats->record('hero', '*', 'b', impressions: 3000, rewards: 900);
    $stats->record('hero', '*', 'a', impressions: 3000, rewards: 30);
    $stats->record('hero', '*', 'c', impressions: 3000, rewards: 30);
    $this->travelTo('2026-11-27 10:00:20');

    $this->artisan('bandit:learn')->assertSuccessful();

    expect($this->app->make(SnapshotStore::class)->get('hero')->payload['*']['b']['weight'])->toBeGreaterThan(0.99);
});

it('flushes on demand', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered']);
    $this->travelTo('2026-11-27 10:00:03');
    $this->app->make(StatsStore::class)->record('hero', '*', 'b', impressions: 2);
    $this->travelTo('2026-11-27 10:00:20');

    $this->artisan('bandit:flush')->assertSuccessful();

    expect($this->stats('b')['impressions'])->toBe(2);
});

it('fails on an unknown policy', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase', 'policy' => 'nope']);

    $this->artisan('bandit:learn');
})->throws(InvalidArgumentException::class);

it('uses the policy each experiment asks for', function () {
    Bandit::define('greedy', ['variants' => ['x', 'y'], 'goal' => 'g', 'policy' => 'epsilon_greedy', 'options' => ['epsilon' => 0.2]]);
    Bandit::define('bound', ['variants' => ['x', 'y'], 'goal' => 'g', 'policy' => 'ucb1']);
    $stats = $this->app->make(StatsStore::class);

    foreach (['greedy', 'bound'] as $experiment) {
        $stats->record($experiment, '*', 'x', impressions: 5000, rewards: 100);
        $stats->record($experiment, '*', 'y', impressions: 5000, rewards: 900);
    }

    $this->artisan('bandit:learn')->assertSuccessful();
    $snapshots = $this->app->make(SnapshotStore::class);

    expect($snapshots->get('greedy')->payload['*']['y']['weight'])->toBe(0.9)
        ->and($snapshots->get('bound')->payload['*']['y']['weight'])->toBe(1.0);
});

it('schedules learning every minute on one server', function () {
    $event = collect($this->app->make(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command, 'bandit:learn'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('leaves the scheduler alone when asked to', function () {
    $this->reconfigure(['bandit.learn.schedule' => false]);
    $this->app->forgetInstance(Schedule::class);

    $events = collect($this->app->make(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command, 'bandit:learn'));

    expect($events)->toBeEmpty();

    $this->artisan('bandit:learn')->assertSuccessful();
});

it('keeps learning on its own when asked to', function () {
    Sleep::fake();
    $rounds = 0;
    Sleep::whenFakingSleep(function () use (&$rounds) {
        if (++$rounds === 3) {
            throw new RuntimeException('enough');
        }
    });

    try {
        $this->artisan('bandit:learn', ['--every' => 45])->run();
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('enough');
    }

    Sleep::assertSleptTimes(3);
    Sleep::assertSequence([Sleep::for(45)->seconds(), Sleep::for(45)->seconds(), Sleep::for(45)->seconds()]);

    expect($this->app->make(SnapshotStore::class)->get('hero'))->not->toBeNull();
});

it('survives a failing round when it keeps running', function () {
    Exceptions::fake();
    Sleep::fake();
    Bandit::define('broken', ['variants' => ['x', 'y'], 'goal' => 'g', 'policy' => 'nope']);
    $rounds = 0;
    Sleep::whenFakingSleep(function () use (&$rounds) {
        if (++$rounds === 2) {
            throw new RuntimeException('enough');
        }
    });

    try {
        $this->artisan('bandit:learn', ['--every' => 1])->run();
    } catch (RuntimeException) {
    }

    Exceptions::assertReported(InvalidArgumentException::class);
    expect($rounds)->toBe(2);
});

it('stops cleanly when the process is told to', function () {
    // Laravel turns signal handling off under tests; this test needs it on.
    Signals::resolveAvailabilityUsing(fn () => true);
    // Caught here too, so a missing handler fails the test instead of ending the process.
    pcntl_signal(SIGTERM, fn () => null);
    Sleep::fake();
    $rounds = 0;
    Sleep::whenFakingSleep(function () use (&$rounds) {
        $rounds++;

        if ($rounds === 2) {
            posix_kill(posix_getpid(), SIGTERM);
        }

        if ($rounds === 5) {
            throw new RuntimeException('it did not stop');
        }
    });

    try {
        $this->artisan('bandit:learn', ['--every' => 30])->assertSuccessful();
    } finally {
        Signals::resolveAvailabilityUsing(fn () => false);
        pcntl_signal(SIGTERM, SIG_DFL);
    }

    expect($rounds)->toBe(2);
})->skip(fn () => ! extension_loaded('pcntl') || ! extension_loaded('posix'), 'needs the pcntl and posix extensions');

it('stops cleanly on an interrupt too', function () {
    Signals::resolveAvailabilityUsing(fn () => true);
    // Caught here too, so a missing handler fails the test instead of ending the process.
    pcntl_signal(SIGINT, fn () => null);
    Sleep::fake();
    $rounds = 0;
    Sleep::whenFakingSleep(function () use (&$rounds) {
        $rounds++;

        if ($rounds === 2) {
            posix_kill(posix_getpid(), SIGINT);
        }

        if ($rounds === 5) {
            throw new RuntimeException('it did not stop');
        }
    });

    try {
        $this->artisan('bandit:learn', ['--every' => 30])->assertSuccessful();
    } finally {
        Signals::resolveAvailabilityUsing(fn () => false);
        pcntl_signal(SIGINT, SIG_DFL);
    }

    expect($rounds)->toBe(2);
})->skip(fn () => ! extension_loaded('pcntl') || ! extension_loaded('posix'), 'needs the pcntl and posix extensions');

it('treats an interval below one second as one second', function () {
    Sleep::fake();
    Sleep::whenFakingSleep(fn () => throw new RuntimeException('enough'));

    try {
        $this->artisan('bandit:learn', ['--every' => 0])->run();
    } catch (RuntimeException) {
    }

    Sleep::assertSequence([Sleep::for(1)->seconds()]);
});

it('describes each variant by its share, and its status when it is not serving normally', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase']);

    $this->artisan('bandit:learn', ['experiment' => 'pricing'])
        ->expectsOutput('pricing: x 50.0%, y 50.0%')
        ->assertSuccessful();
});

it('flushes nothing with the database driver', function () {
    $this->artisan('bandit:flush')->assertSuccessful();
});

it('learns nothing when asked for an experiment that does not exist', function () {
    $this->artisan('bandit:learn', ['experiment' => 'nope'])->doesntExpectOutputToContain(':')->assertSuccessful();

    expect(DB::table('bandit_snapshots')->count())->toBe(0);
});
