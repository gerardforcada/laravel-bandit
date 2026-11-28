<?php

use Forcada\Bandit\Contracts\EventLog;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Events\DatabaseEventLog;
use Forcada\Bandit\Events\NullEventLog;
use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Snapshot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->reconfigure(['bandit.experiments.definitions.hero' => [
        'variants' => ['a', 'b', 'c'],
        'goal' => 'signup',
        'policy' => 'linucb',
        'segments' => ['device' => ['mobile', 'desktop']],
    ]]);
    Bandit::resolveAttributesUsing(fn (Request $request) => ['device' => $request->header('X-Device')]);

    // Mobile visitors convert on b, desktop visitors on c, a nowhere.
    $this->seed = function () {
        $stats = $this->app->make(StatsStore::class);

        foreach (['mobile' => 'b', 'desktop' => 'c', 'other' => 'a'] as $segment => $best) {
            foreach (['a', 'b', 'c'] as $variant) {
                $stats->record('hero', $segment, $variant, impressions: 1000, rewards: $variant === $best ? 300 : 30);
            }
        }
    };

    $this->from = fn (?string $device, string $uri = '/component', ?string $visitor = null) => $this
        ->withHeaders($device === null ? [] : ['X-Device' => $device])
        ->visit($uri, [], $visitor);
});

it('splits visitors evenly before the first learning run', function () {
    $seen = [];

    for ($i = 0; $i < 60; $i++) {
        $seen[trim(($this->from)('mobile')->getContent())] = true;
    }

    expect(array_keys($seen))->toEqualCanonicalizing(['AAA', 'BBB', 'CCC']);
});

it('learns a model per variant and serves each visitor by it', function () {
    ($this->seed)();

    $this->artisan('bandit:learn')->expectsOutput('hero: model per variant')->assertSuccessful();

    $snapshot = $this->app->make(SnapshotStore::class)->get('hero');

    expect($snapshot->type)->toBe(Snapshot::LINEAR)
        ->and(array_keys($snapshot->payload['variants']))->toBe(['a', 'b', 'c']);

    for ($i = 0; $i < 10; $i++) {
        ($this->from)('mobile')->assertSee('BBB');
        ($this->from)('desktop')->assertSee('CCC');
        ($this->from)('tablet')->assertSee('AAA');
        ($this->from)(null)->assertSee('AAA');
    }
});

it('says which variants it is still proving', function () {
    $stats = $this->app->make(StatsStore::class);
    $stats->record('hero', 'mobile', 'a', impressions: 500, rewards: 50);

    $this->artisan('bandit:learn')->expectsOutput('hero: model per variant, still proving b, c')->assertSuccessful();
});

it('counts impressions and rewards under the visitor\'s segment and keeps their variant', function () {
    ($this->seed)();
    $this->learn();

    $first = ($this->from)('mobile');
    $vid = $this->cookie($first, 'bandit_vid');
    $this->withHeaders(['X-Device' => 'desktop'])->visit('/component', ['hero' => 'b'], $vid)->assertSee('BBB');
    $this->withHeaders(['X-Device' => 'desktop'])->visit('/signup', ['hero' => 'b'], $vid);

    $row = DB::table('bandit_stats')->where(['experiment' => 'hero', 'segment' => 'mobile', 'variant' => 'b'])->selectRaw('sum(impressions) as i, sum(rewards) as r')->first();

    expect([(int) $row->i, (int) $row->r])->toBe([1001, 301]);
});

it('reassigns a visitor holding a variant the model no longer has', function () {
    ($this->seed)();
    $this->learn();

    $this->withHeaders(['X-Device' => 'mobile'])->visit('/component', ['hero' => 'removed'])->assertSee('BBB');
});

it('publishes the model and the declaration for browsers and edge workers', function () {
    ($this->seed)();
    $this->learn();

    $published = $this->get('/bandit/snapshots')->json('experiments.hero');

    expect($published['type'])->toBe('linear')
        ->and($published['segments'])->toBe(['device' => ['mobile', 'desktop']])
        ->and($published['payload']['alpha'])->toBe(1.0)
        ->and($published['payload']['variants']['b']['theta'])->toHaveCount(3)
        ->and($published['payload']['variants']['b']['inverse'])->toHaveCount(3)
        ->and($published['payload']['variants']['b']['proven'])->toBeTrue();
});

it('counts a reported impression for a variant the model has', function () {
    ($this->seed)();
    $this->learn();

    $this->call('POST', '/bandit/events', cookies: ['bandit_vid' => self::VISITOR], server: ['HTTP_USER_AGENT' => self::BROWSER, 'HTTP_X_DEVICE' => 'desktop'], content: json_encode([
        'events' => [['type' => 'impression', 'experiment' => 'hero', 'variant' => 'c'], ['type' => 'impression', 'experiment' => 'hero', 'variant' => 'zzz']],
    ]))->assertNoContent();

    expect((int) DB::table('bandit_stats')->where(['segment' => 'desktop', 'variant' => 'c'])->sum('impressions'))->toBe(1001)
        ->and(DB::table('bandit_stats')->where('variant', 'zzz')->count())->toBe(0);
});

it('keeps no record of events unless asked to', function () {
    expect($this->app->make(EventLog::class))->toBeInstanceOf(NullEventLog::class);

    ($this->from)('mobile', visitor: self::VISITOR);

    expect(DB::table('bandit_events')->count())->toBe(0);
});

it('records every counted event with its segment when asked to', function () {
    $this->reconfigure(['bandit.events.driver' => 'database']);
    Bandit::resolveAttributesUsing(fn (Request $request) => ['device' => $request->header('X-Device')]);
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->travelTo('2026-11-27 10:00:00');

    ($this->from)('mobile', visitor: self::VISITOR);
    ($this->from)('mobile', visitor: self::VISITOR);
    ($this->from)('desktop', '/signup', self::VISITOR);
    ($this->from)('desktop', '/signup', self::VISITOR);

    $rows = DB::table('bandit_events')->orderBy('id')->get()->map(fn ($row) => [$row->experiment, $row->variant, $row->segment, $row->type, (float) $row->value, (int) $row->created_at])->all();

    expect($this->app->make(EventLog::class))->toBeInstanceOf(DatabaseEventLog::class)
        ->and($rows)->toBe([
            ['hero', 'b', 'mobile', 'impression', 1.0, strtotime('2026-11-27 10:00:00 UTC')],
            // The reward came from a desktop request; it belongs with its impression.
            ['hero', 'b', 'mobile', 'reward', 1.0, strtotime('2026-11-27 10:00:00 UTC')],
        ])
        ->and(collect(DB::getSchemaBuilder()->getColumnListing('bandit_events'))->contains(fn ($column) => str_contains($column, 'visitor')))->toBeFalse();
});

it('rejects an unknown events driver', function () {
    $this->reconfigure(['bandit.events.driver' => 'nope']);
    $this->app->make(EventLog::class);
})->throws(InvalidArgumentException::class, 'Unknown events driver [nope].');

it('drops its events table when rolled back', function () {
    (require __DIR__.'/../../database/migrations/2026_01_02_000000_create_bandit_events_table.php')->down();

    expect(DB::getSchemaBuilder()->hasTable('bandit_events'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasTable('bandit_stats'))->toBeTrue();
});
