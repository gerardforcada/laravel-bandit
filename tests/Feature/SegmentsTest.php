<?php

use Forcada\Bandit\Contracts\AttributeResolver;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Snapshot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/**
 * Impressions and rewards recorded for a variant in a segment.
 *
 * @return array{int, int}
 */
function segmentStats(string $segment, string $variant, string $experiment = 'hero'): array
{
    $row = DB::table('bandit_stats')->where(compact('experiment', 'segment', 'variant'))
        ->selectRaw('coalesce(sum(impressions), 0) as i, coalesce(sum(rewards), 0) as r')->first();

    return [(int) $row->i, (int) $row->r];
}

beforeEach(function () {
    $this->reconfigure(['bandit.experiments.definitions.hero.segments' => ['device' => ['mobile', 'desktop']]]);
    // The device is whatever the X-Device header says.
    Bandit::resolveAttributesUsing(fn (Request $request) => ['device' => $request->header('X-Device')]);

    $entry = fn (float $weight) => ['weight' => $weight, 'status' => 'active'];
    $this->app->make(SnapshotStore::class)->put(new Snapshot('hero', Snapshot::WEIGHTS, 1, 'a', [
        '*' => ['a' => $entry(1.0), 'b' => $entry(0.0), 'c' => $entry(0.0)],
        'mobile' => ['a' => $entry(0.0), 'b' => $entry(1.0), 'c' => $entry(0.0)],
        'desktop' => ['a' => $entry(0.0), 'b' => $entry(0.0), 'c' => $entry(1.0)],
    ]));

    $this->from = fn (?string $device, string $uri = '/component', ?string $visitor = 'segment-visitor-0001', array $assignments = []) => $this
        ->withHeaders($device === null ? [] : ['X-Device' => $device])
        ->visit($uri, $assignments, $visitor);
});

it('serves each segment by its own weights', function () {
    ($this->from)('mobile', visitor: null)->assertSee('BBB');
    ($this->from)('desktop', visitor: null)->assertSee('CCC');
});

it('serves a segment without weights of its own by everyone\'s', function () {
    ($this->from)('tablet', visitor: null)->assertSee('AAA');
    ($this->from)(null, visitor: null)->assertSee('AAA');
});

it('counts impressions and rewards under the visitor\'s segment', function () {
    ($this->from)('mobile', visitor: 'mobile-visitor-0001');
    ($this->from)('desktop', visitor: 'desktop-visitor-001');
    ($this->from)('tablet', visitor: 'tablet-visitor-0001');
    ($this->from)('mobile', '/signup', 'mobile-visitor-0001');
    ($this->from)('tablet', '/signup', 'tablet-visitor-0001');

    expect(segmentStats('mobile', 'b'))->toBe([1, 1])
        ->and(segmentStats('desktop', 'c'))->toBe([1, 0])
        ->and(segmentStats('other', 'a'))->toBe([1, 1])
        ->and(DB::table('bandit_stats')->where('segment', '*')->count())->toBe(0);
});

it('rewards the segment the impression was counted in, wherever the reward comes from', function () {
    ($this->from)('mobile');
    ($this->from)('desktop', '/signup');

    expect(segmentStats('mobile', 'b'))->toBe([1, 1])
        ->and(DB::table('bandit_stats')->where('segment', 'desktop')->count())->toBe(0);
});

it('counts a reported impression under the segment the application sees', function () {
    $this->app['cookie']->flushQueuedCookies();

    $this->call('POST', '/bandit/events', cookies: ['bandit_vid' => self::VISITOR], server: ['HTTP_USER_AGENT' => self::BROWSER, 'HTTP_X_DEVICE' => 'desktop'], content: json_encode([
        'events' => [['type' => 'impression', 'experiment' => 'hero', 'variant' => 'c', 'segment' => 'mobile']],
    ]))->assertNoContent();

    expect(segmentStats('desktop', 'c'))->toBe([1, 0]);
});

it('reassigns a visitor whose variant is retired in their segment only', function () {
    $entry = fn (float $weight, string $status = 'active') => ['weight' => $weight, 'status' => $status];
    $this->app->make(SnapshotStore::class)->put(new Snapshot('hero', Snapshot::WEIGHTS, 2, 'a', [
        '*' => ['a' => $entry(1.0), 'b' => $entry(0.0), 'c' => $entry(0.0)],
        'mobile' => ['a' => $entry(0.0, 'retired'), 'b' => $entry(1.0), 'c' => $entry(0.0)],
    ]));

    ($this->from)('mobile', assignments: ['hero' => 'a'])->assertSee('BBB');
    ($this->from)('desktop', visitor: 'desktop-visitor-001', assignments: ['hero' => 'a'])->assertSee('AAA');
});

it('learns weights for each segment from what was recorded there', function () {
    $stats = $this->app->make(StatsStore::class);

    foreach (['mobile' => 'b', 'desktop' => 'c'] as $segment => $best) {
        foreach (['a', 'b', 'c'] as $variant) {
            $stats->record('hero', $segment, $variant, impressions: 2000, rewards: $variant === $best ? 400 : 40);
        }
    }

    $this->artisan('bandit:learn')->assertSuccessful();
    $payload = $this->app->make(SnapshotStore::class)->get('hero')->payload;

    expect(array_keys($payload))->toBe(['*', 'mobile', 'desktop'])
        ->and($payload['mobile']['b']['weight'])->toBeGreaterThan(0.99)
        ->and($payload['desktop']['c']['weight'])->toBeGreaterThan(0.99)
        ->and($payload['*']['a']['weight'])->toBeLessThan(0.01);
});

it('publishes the declaration so browsers can place the visitor', function () {
    $this->get('/bandit/snapshots')
        ->assertJsonPath('experiments.hero.segments', ['device' => ['mobile', 'desktop']])
        ->assertJsonPath('experiments.hero.payload.mobile.b.weight', 1.0);
});

it('buffers and flushes every segment', function () {
    $this->reconfigure(['bandit.stats.driver' => 'buffered', 'bandit.stats.buffer.flush' => 'command']);
    Bandit::resolveAttributesUsing(fn (Request $request) => ['device' => $request->header('X-Device')]);

    $this->travelTo('2026-11-27 10:00:03');
    ($this->from)('mobile', visitor: 'mobile-visitor-0001');
    ($this->from)('tablet', visitor: 'tablet-visitor-0001');
    ($this->from)('mobile', '/signup', 'mobile-visitor-0001');
    $this->travelTo('2026-11-27 10:00:14');
    $this->artisan('bandit:flush')->assertSuccessful();

    expect(segmentStats('mobile', 'b'))->toBe([1, 1])
        ->and(segmentStats('other', 'a'))->toBe([1, 0]);
});

it('asks for the attributes once per request and shares them', function () {
    $calls = 0;
    Bandit::resolveAttributesUsing(function () use (&$calls) {
        $calls++;

        return ['device' => 'mobile', 'plan' => 'pro'];
    });
    $this->app['router']->middleware('web')->get('/attributes', fn () => json_encode([Bandit::variant('hero'), Bandit::shows('hero', 'b'), Bandit::attributes()]));

    $this->visit('/attributes')->assertContent('["b",true,{"device":"mobile","plan":"pro"}]');

    expect($calls)->toBe(1);
});

it('takes the attributes from the configured resolver class', function () {
    $this->reconfigure(['bandit.attributes.resolver' => AlwaysDesktop::class]);

    $this->visit('/component', visitor: null)->assertSee('CCC');
});

it('prefers the closure to the configured resolver class', function () {
    $this->reconfigure(['bandit.attributes.resolver' => AlwaysDesktop::class]);
    Bandit::resolveAttributesUsing(fn () => ['device' => 'mobile']);

    $this->visit('/component', visitor: null)->assertSee('BBB');

    Bandit::resolveAttributesUsing(null);
    $this->visit('/component', visitor: null)->assertSee('CCC');
});

it('knows nothing about the visitor without a resolver', function () {
    Bandit::resolveAttributesUsing(null);

    expect(Bandit::attributes())->toBe([]);
    $this->visit('/component', visitor: null)->assertSee('AAA');
});

it('serves the control and reports when the attributes cannot be resolved', function () {
    Exceptions::fake();
    Bandit::resolveAttributesUsing(fn () => throw new RuntimeException('geo lookup is down'));

    $this->visit('/component')->assertOk()->assertSee('AAA');

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'geo lookup is down');
    expect(DB::table('bandit_stats')->count())->toBe(0);
});

it('leaves experiments without segments in the segment for everyone', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'signup']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');
    $this->app['router']->middleware('web')->get('/pricing', fn () => Bandit::shows('pricing', 'y') ? 'y' : 'x');

    $this->withHeaders(['X-Device' => 'mobile'])->visit('/pricing')->assertContent('y');

    expect(segmentStats('*', 'y', 'pricing'))->toBe([1, 0]);
});

final class AlwaysDesktop implements AttributeResolver
{
    public function attributes(Request $request): array
    {
        return ['device' => 'desktop'];
    }
}
