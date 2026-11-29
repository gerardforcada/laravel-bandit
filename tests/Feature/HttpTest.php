<?php

use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Http\TrialCookie;
use Forcada\Bandit\Tests\TestCase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Exceptions;

it('publishes the snapshots', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase']);
    $this->weights(['a' => 0.25, 'b' => 0.75, 'c' => 0], ['c' => 'retired']);

    $response = $this->get('/bandit/snapshots');

    $response->assertOk()->assertExactJson(['experiments' => [
        'hero' => [
            'enabled' => true,
            'control' => 'a',
            'segments' => [],
            'type' => 'weights',
            'version' => 1,
            'payload' => ['*' => [
                'a' => ['weight' => 0.25, 'status' => 'active'],
                'b' => ['weight' => 0.75, 'status' => 'active'],
                'c' => ['weight' => 0, 'status' => 'retired'],
            ]],
        ],
        // Not learned yet: an even split.
        'pricing' => [
            'enabled' => true,
            'control' => 'x',
            'segments' => [],
            'type' => 'weights',
            'version' => 0,
            'payload' => ['*' => [
                'x' => ['weight' => 0.5, 'status' => 'active'],
                'y' => ['weight' => 0.5, 'status' => 'active'],
            ]],
        ],
    ]]);

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=30')
        ->and($response->headers->get('ETag'))->not->toBeNull()
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
});

it('answers not modified to a matching etag', function () {
    $this->weights(['a' => 1, 'b' => 0, 'c' => 0]);
    $etag = $this->get('/bandit/snapshots')->headers->get('ETag');

    $this->withHeader('If-None-Match', $etag)->get('/bandit/snapshots')->assertStatus(304);

    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $this->withHeader('If-None-Match', $etag)->get('/bandit/snapshots')->assertOk();
});

it('publishes experiments as disabled when switched off', function () {
    $this->weights(['a' => 1, 'b' => 0, 'c' => 0]);
    $this->reconfigure(['bandit.enabled' => false]);

    $this->get('/bandit/snapshots')->assertJsonPath('experiments.hero.enabled', false)->assertJsonPath('experiments.hero.control', 'a');
});

it('publishes an experiment as disabled when it is switched off', function () {
    $this->weights(['a' => 1, 'b' => 0, 'c' => 0]);
    $this->reconfigure(['bandit.experiments.definitions.hero.enabled' => false]);

    $this->get('/bandit/snapshots')->assertJsonPath('experiments.hero.enabled', false);
});

it('publishes an empty object without experiments', function () {
    $this->reconfigure(['bandit.experiments.definitions' => []]);

    expect($this->get('/bandit/snapshots')->getContent())->toBe('{"experiments":{}}');
});

it('counts impressions and rewards reported by the browser', function () {
    $this->weights(['a' => 0.5, 'b' => 0.5, 'c' => 0]);

    $this->beacon([['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b']])->assertNoContent();
    $this->beacon([['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b']])->assertNoContent();
    $this->beacon([['type' => 'reward', 'goal' => 'signup'], ['type' => 'reward', 'goal' => 'signup']])->assertNoContent();

    expect($this->stats('b'))->toMatchArray(['impressions' => 1, 'rewards' => 1]);
});

it('ignores reported impressions that cannot be real', function (array $event, ?string $visitor, string $agent) {
    Exceptions::fake();
    $this->weights(['a' => 0.5, 'b' => 0.5, 'c' => 0], ['c' => 'retired']);

    $this->beacon([$event], $visitor, $agent)->assertNoContent()->assertContent('');

    // Ignored, not failed: nothing was thrown and swallowed on the way.
    Exceptions::assertNothingReported();

    expect($this->stats('a')['impressions'] + $this->stats('b')['impressions'] + $this->stats('c')['impressions'])->toBe(0);
})->with([
    'unknown experiment' => [['type' => 'impression', 'experiment' => 'nope', 'variant' => 'b'], TestCase::VISITOR, TestCase::BROWSER],
    'unknown variant' => [['type' => 'impression', 'experiment' => 'hero', 'variant' => 'zzz'], TestCase::VISITOR, TestCase::BROWSER],
    'retired variant' => [['type' => 'impression', 'experiment' => 'hero', 'variant' => 'c'], TestCase::VISITOR, TestCase::BROWSER],
    'no visitor' => [['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b'], null, TestCase::BROWSER],
    'forged visitor' => [['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b'], '<script>', TestCase::BROWSER],
    'bot' => [['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b'], TestCase::VISITOR, 'Googlebot/2.1 (+http://www.google.com/bot.html)'],
    'wrong types' => [['type' => 'impression', 'experiment' => ['hero'], 'variant' => 5], TestCase::VISITOR, TestCase::BROWSER],
    'experiment of the wrong type' => [['type' => 'impression', 'experiment' => ['hero'], 'variant' => 'b'], TestCase::VISITOR, TestCase::BROWSER],
    'variant of the wrong type' => [['type' => 'impression', 'experiment' => 'hero', 'variant' => 5], TestCase::VISITOR, TestCase::BROWSER],
    'no variant' => [['type' => 'impression', 'experiment' => 'hero'], TestCase::VISITOR, TestCase::BROWSER],
    'unknown type' => [['type' => 'click', 'experiment' => 'hero', 'variant' => 'b'], TestCase::VISITOR, TestCase::BROWSER],
    'no type' => [['experiment' => 'hero', 'variant' => 'b'], TestCase::VISITOR, TestCase::BROWSER],
]);

it('ignores events that are not objects', function () {
    $this->weights(['a' => 0.5, 'b' => 0.5, 'c' => 0]);

    $this->call('POST', '/bandit/events', cookies: ['bandit_vid' => self::VISITOR], server: ['HTTP_USER_AGENT' => self::BROWSER], content: '{"events":["impression",5,null,[["type"]]]}')
        ->assertNoContent();

    expect($this->stats('b')['impressions'])->toBe(0);
});

it('ignores rewards that cannot be real', function (array $event) {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->visit('/component', ['hero' => 'b']);

    $this->beacon([$event])->assertNoContent();

    expect($this->stats('b')['rewards'])->toBe(0);
})->with([
    'no goal' => [['type' => 'reward']],
    'goal of the wrong type' => [['type' => 'reward', 'goal' => ['signup']]],
    'value that is not a number' => [['type' => 'reward', 'goal' => 'signup', 'value' => 'lots']],
    'another goal' => [['type' => 'reward', 'goal' => 'purchase']],
]);

it('counts a reported reward with its value', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase', 'reward' => 'numeric']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');

    $this->beacon([['type' => 'impression', 'experiment' => 'pricing', 'variant' => 'y']]);
    $this->beacon([['type' => 'reward', 'goal' => 'purchase', 'value' => '19.5']])->assertNoContent();

    expect($this->stats('y', 'pricing'))->toMatchArray(['rewards' => 1, 'reward_sum' => 19.5]);
});

it('counts reported impressions before the learner has run', function () {
    $this->beacon([['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b']])->assertNoContent();

    expect($this->stats('b')['impressions'])->toBe(1);
});

it('rejects malformed beacons', function (string $body) {
    $this->call('POST', '/bandit/events', content: $body)->assertStatus(422)->assertContent('');
})->with(['', 'nope', '{"events":"x"}', '[]', json_encode(['events' => array_fill(0, 51, ['type' => 'reward', 'goal' => 'signup'])])]);

it('sets no cookies for a beacon that counts nothing', function () {
    $this->weights(['a' => 0.5, 'b' => 0.5, 'c' => 0]);

    $response = $this->beacon([['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b']], visitor: null);

    expect($response->headers->has('Set-Cookie'))->toBeFalse();
});

it('answers a counted beacon with the trial cookie', function () {
    $this->weights(['a' => 0.5, 'b' => 0.5, 'c' => 0]);
    $this->travelTo('2026-11-27 10:00:00');

    $response = $this->beacon([['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b']]);
    $cookie = $response->getCookie('bandit_seen', false);

    expect($cookie->getValue())->toBe('hero.b.'.(strtotime('2026-11-27 10:00:00 UTC') + 86400))
        ->and($cookie->isHttpOnly())->toBeFalse()
        ->and($this->cookie($response, 'bandit_vid'))->toBeNull();
});

it('skips the trial store for a beacon the cookie already covers', function () {
    $this->weights(['a' => 0.5, 'b' => 0.5, 'c' => 0]);

    $response = $this->beacon(
        [['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b']],
        seen: ['hero' => ['variant' => 'b', 'until' => time() + 600]],
    );

    expect($this->stats('b')['impressions'])->toBe(0)
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
});

it('keeps freshly assigned responses out of shared caches', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $fresh = $this->visit('/cached', visitor: null);
    $held = $this->visit('/cached', ['hero' => 'b']);

    expect($fresh->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($held->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and($this->cookie($held))->toBeNull()
        ->and($this->cookie($held, 'bandit_vid'))->toBeNull();
});

it('keeps bot responses out of shared caches', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $bot = $this->visit('/cached', ['hero' => 'b'], agent: 'Googlebot/2.1 (+http://www.google.com/bot.html)');

    $bot->assertContent('a');
    expect($bot->headers->get('Cache-Control'))->toContain('no-store');
});

it('keeps responses that set a cookie of the visitor out of shared caches', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->app['router']->middleware(['web', 'bandit.cache'])->get('/cached-component', fn () => Blade::render(
        '<x-bandit name="hero"><x-slot:b>BBB</x-slot></x-bandit>',
    ));

    $first = $this->visit('/cached-component', ['hero' => 'b'], visitor: null);
    $seen = TrialCookie::decode($this->cookie($first, 'bandit_seen'));
    $later = $this->visit('/cached-component', ['hero' => 'b'], $this->cookie($first, 'bandit_vid'), seen: $seen);

    expect($this->cookie($first, 'bandit_vid'))->not->toBeNull()
        ->and($first->headers->get('Cache-Control'))->toContain('no-store')
        ->and($later->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and($this->cookie($later, 'bandit_seen'))->toBeNull();
});

it('leaves pages cacheable in client mode whoever asks', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->reconfigure(['bandit.impressions' => 'client']);
    $this->app['router']->middleware(['web', 'bandit.cache'])->get('/cached-component', fn () => Blade::render(
        '<x-bandit name="hero"><x-slot:b>BBB</x-slot></x-bandit>',
    ));

    $response = $this->visit('/cached-component', ['hero' => 'b'], visitor: null);

    expect($response->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and($this->cookie($response, 'bandit_vid'))->toBeNull();
});

it('leaves a switched off experiment cacheable', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->reconfigure(['bandit.enabled' => false]);

    expect($this->visit('/cached', visitor: null)->headers->get('Cache-Control'))->not->toContain('no-store');
});

it('accepts as many events in a beacon as its limit', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $events = array_fill(0, 49, ['type' => 'reward', 'goal' => 'nothing']);
    $events[] = ['type' => 'impression', 'experiment' => 'hero', 'variant' => 'b'];

    $this->beacon($events)->assertNoContent();

    expect($this->stats('b')['impressions'])->toBe(1);
});

it('counts a reported reward without a value as one', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase', 'reward' => 'numeric']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');

    $this->beacon([['type' => 'impression', 'experiment' => 'pricing', 'variant' => 'y']]);
    $this->beacon([['type' => 'reward', 'goal' => 'purchase']]);

    expect($this->stats('y', 'pricing'))->toMatchArray(['rewards' => 1, 'reward_sum' => 1.0]);
});

it('lets browsers cache the snapshots for the configured time', function () {
    $this->reconfigure(['bandit.snapshots.max_age' => 120]);

    expect($this->get('/bandit/snapshots')->headers->get('Cache-Control'))->toContain('max-age=120');
});

it('applies the configured middleware to the events endpoint only', function () {
    $events = collect(app('router')->getRoutes())->first(fn ($route) => $route->getName() === 'bandit.events');
    $snapshots = collect(app('router')->getRoutes())->first(fn ($route) => $route->getName() === 'bandit.snapshots');

    expect($events->uri())->toBe('bandit/events')
        ->and($events->methods())->toBe(['POST'])
        ->and($snapshots->uri())->toBe('bandit/snapshots')
        ->and($snapshots->gatherMiddleware())->toBe([]);
});

it('publishes the segments of every experiment as an object', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    expect($this->get('/bandit/snapshots')->getContent())->toContain('"segments":{}');
});
