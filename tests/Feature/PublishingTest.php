<?php

use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Snapshots\SnapshotPublisher;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

it('writes nowhere unless a disk is configured', function () {
    Storage::fake('public');

    $this->artisan('bandit:learn')->assertSuccessful();

    expect(config('bandit.snapshots.disk'))->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('writes the snapshots document to the configured disk after learning', function () {
    Storage::fake('cdn');
    $this->reconfigure(['bandit.snapshots.disk' => 'cdn']);

    $this->artisan('bandit:learn')->assertSuccessful();

    Storage::disk('cdn')->assertExists('bandit/snapshots.json');

    expect(Storage::disk('cdn')->get('bandit/snapshots.json'))->toBe($this->get('/bandit/snapshots')->getContent())
        ->and(Storage::disk('cdn')->getVisibility('bandit/snapshots.json'))->toBe('public')
        ->and(json_decode(Storage::disk('cdn')->get('bandit/snapshots.json'), true)['experiments']['hero']['version'])->toBeGreaterThan(0);
});

it('writes to the configured path', function () {
    Storage::fake('cdn');
    $this->reconfigure(['bandit.snapshots.disk' => 'cdn', 'bandit.snapshots.path' => 'experiments/live.json']);

    $this->artisan('bandit:learn')->assertSuccessful();

    expect(Storage::disk('cdn')->allFiles())->toBe(['experiments/live.json']);
});

it('publishes what is switched off as switched off', function () {
    Storage::fake('cdn');
    $this->reconfigure(['bandit.snapshots.disk' => 'cdn', 'bandit.enabled' => false]);

    $this->artisan('bandit:learn')->assertSuccessful();

    expect(json_decode(Storage::disk('cdn')->get('bandit/snapshots.json'), true)['experiments']['hero']['enabled'])->toBeFalse();
});

it('writes an object, not a list, when there are no experiments', function () {
    $this->reconfigure(['bandit.experiments.definitions' => []]);

    expect($this->app->make(SnapshotPublisher::class)->document())->toBe('{"experiments":{}}')
        ->and($this->get('/bandit/snapshots')->getContent())->toBe('{"experiments":{}}');
});

it('keeps whole numbers as decimals in the document', function () {
    $this->weights(['a' => 0.0, 'b' => 1.0, 'c' => 0.0]);

    expect($this->app->make(SnapshotPublisher::class)->document())->toContain('"b":{"weight":1.0,"status":"active"}')
        ->and($this->get('/bandit/snapshots')->getContent())->toContain('"b":{"weight":1.0,"status":"active"}');
});

it('fails the command when the disk refuses the document', function () {
    $this->reconfigure(['bandit.snapshots.disk' => 'cdn']);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->once()->with('bandit/snapshots.json', Mockery::type('string'), 'public')->andReturnFalse();
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('disk')->once()->with('cdn')->andReturn($disk);
    $this->app->instance('filesystem', $factory);

    $this->artisan('bandit:learn');
})->throws(RuntimeException::class, 'Could not write the snapshots to [bandit/snapshots.json] on disk [cdn].');

it('keeps learning when the disk refuses the document and it runs on its own', function () {
    Exceptions::fake();
    Sleep::fake();
    Sleep::whenFakingSleep(fn () => throw new LogicException('enough'));
    $this->reconfigure(['bandit.snapshots.disk' => 'cdn']);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->andReturnFalse();
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('disk')->andReturn($disk);
    $this->app->instance('filesystem', $factory);

    try {
        $this->artisan('bandit:learn', ['--every' => 60])->run();
    } catch (LogicException) {
    }

    Exceptions::assertReported(RuntimeException::class);
    expect(DB::table('bandit_snapshots')->count())->toBe(1);
});

it('publishes again on every round of learning', function () {
    Storage::fake('cdn');
    $this->reconfigure(['bandit.snapshots.disk' => 'cdn']);

    $this->travelTo('2026-11-27 10:00:00');
    $this->artisan('bandit:learn')->assertSuccessful();
    $first = Storage::disk('cdn')->get('bandit/snapshots.json');

    $this->travelTo('2026-11-27 10:01:00');
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase']);
    $this->artisan('bandit:learn')->assertSuccessful();

    expect(Storage::disk('cdn')->get('bandit/snapshots.json'))->not->toBe($first)->toContain('"pricing"');
});
