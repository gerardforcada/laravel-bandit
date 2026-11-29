<?php

use Forcada\Bandit\Context;
use Forcada\Bandit\Contracts\BotDetector;
use Forcada\Bandit\Contracts\EventLog;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Facades\Bandit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

beforeEach(fn () => $this->weights(['a' => 0, 'b' => 1, 'c' => 0]));

it('counts an impression when the variant renders', function () {
    $this->visit('/component')->assertSee('BBB');

    expect($this->stats('b'))->toMatchArray(['impressions' => 1, 'rewards' => 0]);
});

it('does not count an impression for choosing a variant without rendering it', function () {
    $this->visit('/variant')->assertContent('b');

    expect($this->stats('b')['impressions'])->toBe(0);
});

it('counts one impression per visitor inside the attribution window', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/component', ['hero' => 'b'], visitor: 'another-visitor-0001');

    expect($this->stats('b')['impressions'])->toBe(2);
});

it('counts a new impression once the window has passed', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->travel(86401)->seconds();
    $this->visit('/component', ['hero' => 'b']);

    expect($this->stats('b')['impressions'])->toBe(2);
});

it('counts a new impression when the visitor moves to another variant', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/component', ['hero' => 'c']);

    expect($this->stats('b')['impressions'])->toBe(1)
        ->and($this->stats('c')['impressions'])->toBe(1);
});

it('rewards the variant the visitor saw, once', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/signup', ['hero' => 'b']);
    $this->visit('/signup', ['hero' => 'b']);

    expect($this->stats('b'))->toMatchArray(['impressions' => 1, 'rewards' => 1, 'reward_sum' => 1.0]);
});

it('ignores a reward without an impression', function () {
    $this->visit('/signup', ['hero' => 'b']);

    expect($this->stats('b')['rewards'])->toBe(0);
});

it('ignores a reward from a visitor without an id', function () {
    $this->visit('/component', ['hero' => 'b']);
    $response = $this->visit('/signup', ['hero' => 'b'], visitor: null);

    expect($this->stats('b')['rewards'])->toBe(0)
        ->and($this->cookie($response, 'bandit_vid'))->toBeNull();
});

it('ignores a reward after the attribution window', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->travel(86401)->seconds();
    $this->visit('/signup', ['hero' => 'b']);

    expect($this->stats('b')['rewards'])->toBe(0);
});

it('rewards again in a new trial', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/signup', ['hero' => 'b']);
    $this->travel(86401)->seconds();
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/signup', ['hero' => 'b']);

    expect($this->stats('b'))->toMatchArray(['impressions' => 2, 'rewards' => 2]);
});

it('ignores other goals', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->withUnencryptedCookies(['bandit_vid' => self::VISITOR])->get('/variant');
    Bandit::reward('purchase');

    expect($this->stats('b')['rewards'])->toBe(0);
});

it('rewards every experiment sharing the goal', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'signup']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');
    $this->app['router']->middleware('web')->get('/both', function () {
        Bandit::shows('hero', 'b');
        Bandit::shows('pricing', 'y');

        return 'ok';
    });

    $this->visit('/both');
    $this->visit('/signup');

    expect($this->stats('b')['rewards'])->toBe(1)
        ->and($this->stats('y', 'pricing')['rewards'])->toBe(1);
});

it('adds up the value of numeric rewards', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase', 'reward' => 'numeric']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');
    $this->app['router']->middleware('web')->get('/pricing', fn () => Bandit::shows('pricing', 'y') ? 'y' : 'x');
    $this->app['router']->middleware('web')->get('/purchase', function () {
        Bandit::reward('purchase', 49.5);

        return 'ok';
    });

    foreach (['visitor-0000001', 'visitor-0000002'] as $visitor) {
        $this->visit('/pricing', visitor: $visitor)->assertContent('y');
        $this->visit('/purchase', visitor: $visitor);
    }

    expect($this->stats('y', 'pricing'))->toMatchArray(['impressions' => 2, 'rewards' => 2, 'reward_sum' => 99.0]);
});

it('counts a binary reward as one whatever value is passed', function () {
    $this->app['router']->middleware('web')->get('/big', function () {
        Bandit::reward('signup', 500);

        return 'ok';
    });

    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/big', ['hero' => 'b']);

    expect($this->stats('b')['reward_sum'])->toBe(1.0);
});

it('learns from what was recorded', function () {
    $this->reconfigure(['bandit.defaults.rules.min_impressions' => 50]);
    $this->weights(['a' => 1 / 3, 'b' => 1 / 3, 'c' => 1 / 3]);
    $converts = ['a' => 0.1, 'b' => 0.6, 'c' => 0.1];
    mt_srand(5);

    for ($i = 0; $i < 300; $i++) {
        $visitor = sprintf('visitor-%08d', $i);
        $response = $this->visit('/component', visitor: $visitor);
        $variant = substr($this->cookie($response), -1);

        if (mt_rand() / mt_getrandmax() < $converts[$variant]) {
            $this->visit('/signup', ['hero' => $variant], $visitor);
        }
    }

    $this->learn();
    $counts = ['a' => 0, 'b' => 0, 'c' => 0];

    for ($i = 0; $i < 100; $i++) {
        $counts[$this->visit('/variant', visitor: null)->getContent()]++;
    }

    expect($counts['b'])->toBeGreaterThan(95);
});

it('notes the open trial in a cookie', function () {
    $this->travelTo('2026-11-27 10:00:00');

    $response = $this->visit('/component', ['hero' => 'b']);

    expect($this->cookie($response, 'bandit_seen'))->toBe('hero.b.'.(strtotime('2026-11-27 10:00:00 UTC') + 86400));
});

it('does not ask the trial store while the cookie shows an open trial', function () {
    // A visitor the trial store has never seen: only the cookie can stop the count.
    $response = $this->visit('/component', ['hero' => 'b'], visitor: null, seen: ['hero' => ['variant' => 'b', 'until' => time() + 600]]);

    expect($this->stats('b')['impressions'])->toBe(0)
        ->and($this->cookie($response, 'bandit_seen'))->toBeNull()
        ->and($this->cookie($response, 'bandit_vid'))->toBeNull();
});

it('counts again when the cookie has expired or names another variant', function (array $seen) {
    $this->visit('/component', ['hero' => 'b'], seen: $seen);

    expect($this->stats('b')['impressions'])->toBe(1);
})->with([
    'expired' => [['hero' => ['variant' => 'b', 'until' => 1]]],
    'another variant' => [['hero' => ['variant' => 'c', 'until' => 4102444800]]],
    'another experiment' => [['pricing' => ['variant' => 'b', 'until' => 4102444800]]],
]);

it('restores a lost cookie with the end of the trial already open', function () {
    $this->travelTo('2026-11-27 10:00:00');
    $this->visit('/component', ['hero' => 'b']);
    $this->travelTo('2026-11-27 13:00:00');

    $response = $this->visit('/component', ['hero' => 'b']);

    expect($this->stats('b')['impressions'])->toBe(1)
        ->and($this->cookie($response, 'bandit_seen'))->toBe('hero.b.'.(strtotime('2026-11-27 10:00:00 UTC') + 86400));
});

it('keeps the trials of other experiments in the cookie and drops expired ones', function () {
    $this->travelTo('2026-11-27 10:00:00');
    $now = strtotime('2026-11-27 10:00:00 UTC');

    $response = $this->visit('/component', ['hero' => 'b'], seen: [
        'pricing' => ['variant' => 'x', 'until' => $now + 50],
        'old' => ['variant' => 'y', 'until' => $now - 50],
    ]);

    expect($this->cookie($response, 'bandit_seen'))->toBe('hero.b.'.($now + 86400).'~pricing.x.'.($now + 50));
});

it('rewards the variant the visitor moved to', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/component', ['hero' => 'c']);
    $this->visit('/signup', ['hero' => 'c']);

    expect($this->stats('b')['rewards'])->toBe(0)
        ->and($this->stats('c')['rewards'])->toBe(1);
});

it('rewards a new trial even when the previous one was rewarded moments before', function () {
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/signup', ['hero' => 'b']);
    $this->visit('/component', ['hero' => 'c']);
    $this->visit('/signup', ['hero' => 'c']);
    $this->visit('/signup', ['hero' => 'c']);

    expect($this->stats('b')['rewards'])->toBe(1)
        ->and($this->stats('c')['rewards'])->toBe(1);
});

it('gives a new visitor one id for everything counted in a request', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'signup']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');
    $this->app['router']->middleware('web')->get('/both', function () {
        Bandit::shows('hero', 'b');
        Bandit::shows('pricing', 'y');

        return 'ok';
    });

    $first = $this->visit('/both', visitor: null);
    $this->visit('/signup', visitor: $this->cookie($first, 'bandit_vid'));

    expect($this->stats('b')['rewards'])->toBe(1)
        ->and($this->stats('y', 'pricing')['rewards'])->toBe(1);
});

it('replaces a visitor id that is not valid', function (string $id) {
    $response = $this->visit('/component', ['hero' => 'b'], visitor: $id);

    expect($this->cookie($response, 'bandit_vid'))->toMatch('/^[0-9a-f-]{36}$/')
        ->and($this->stats('b')['impressions'])->toBe(1);
})->with(['<script>', 'short', str_repeat('a', 65), 'has spaces in it']);

it('counts again from the second the cookie stops covering the trial', function () {
    $this->travelTo('2026-11-27 10:00:00');
    $now = strtotime('2026-11-27 10:00:00 UTC');

    $this->visit('/component', ['hero' => 'b'], visitor: 'covered-visitor-0001', seen: ['hero' => ['variant' => 'b', 'until' => $now + 1]]);

    expect($this->stats('b')['impressions'])->toBe(0);

    $this->visit('/component', ['hero' => 'b'], visitor: 'expired-visitor-0001', seen: ['hero' => ['variant' => 'b', 'until' => $now]]);

    expect($this->stats('b')['impressions'])->toBe(1);
});

it('drops from the cookie a trial that ends this very second', function () {
    $this->travelTo('2026-11-27 10:00:00');
    $now = strtotime('2026-11-27 10:00:00 UTC');

    $response = $this->visit('/component', ['hero' => 'b'], seen: [
        'ending' => ['variant' => 'x', 'until' => $now],
        'open' => ['variant' => 'y', 'until' => $now + 1],
    ]);

    expect($this->cookie($response, 'bandit_seen'))->toBe('hero.b.'.($now + 86400).'~open.y.'.($now + 1));
});

it('records the squares of numeric rewards', function () {
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase', 'reward' => 'numeric']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');
    $this->app['router']->middleware('web')->get('/pricing', fn () => Bandit::shows('pricing', 'y') ? 'y' : 'x');
    $this->app['router']->middleware('web')->get('/purchase', function () {
        Bandit::reward('purchase', 3.0);

        return 'ok';
    });

    $this->visit('/pricing');
    $this->visit('/purchase');

    expect((float) DB::table('bandit_stats')->where('experiment', 'pricing')->sum('reward_squares'))->toBe(9.0);
});

it('tells the event log about every impression and reward it counts', function () {
    $log = new RecordingEventLog;
    $this->app->instance(EventLog::class, $log);
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'purchase', 'reward' => 'numeric']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');
    $this->app['router']->middleware('web')->get('/pricing', fn () => Bandit::shows('pricing', 'y') ? 'y' : 'x');
    $this->app['router']->middleware('web')->get('/purchase', function () {
        Bandit::reward('purchase', 19.5);

        return 'ok';
    });

    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/component', ['hero' => 'b']);
    $this->visit('/signup', ['hero' => 'b']);
    $this->visit('/signup', ['hero' => 'b']);
    $this->visit('/pricing');
    $this->visit('/purchase');

    expect($log->events)->toBe([
        ['impression', 'hero', 'b', self::VISITOR, false, 1.0, '*'],
        ['reward', 'hero', 'b', self::VISITOR, false, 1.0, '*'],
        ['impression', 'pricing', 'y', self::VISITOR, false, 1.0, '*'],
        ['reward', 'pricing', 'y', self::VISITOR, false, 19.5, '*'],
    ]);
});

it('tells the event log nothing for bots or switched off experiments', function () {
    $log = new RecordingEventLog;
    $this->app->instance(EventLog::class, $log);

    $this->visit('/component', agent: 'Googlebot/2.1 (+http://www.google.com/bot.html)');
    $this->reconfigure(['bandit.enabled' => false]);
    $this->app->instance(EventLog::class, $log);
    $this->visit('/component');
    $this->visit('/signup');

    expect($log->events)->toBe([]);
});

final class RecordingEventLog implements EventLog
{
    /** @var list<array{string, string, string, ?string, bool, float, string}> */
    public array $events = [];

    public function record(string $type, Experiment $experiment, string $variant, string $segment, Context $context, float $value = 1.0): void
    {
        $this->events[] = [$type, $experiment->name, $variant, $context->visitorId, $context->bot, $value, $segment];
    }
}

it('tells the event log the id a new visitor was just given', function () {
    $log = new RecordingEventLog;
    $this->app->instance(EventLog::class, $log);

    $response = $this->visit('/component', ['hero' => 'b'], visitor: null);

    expect($log->events)->toBe([['impression', 'hero', 'b', $this->cookie($response, 'bandit_vid'), false, 1.0, '*']]);
});

it('asks whether the visitor is a bot once per request', function () {
    CountingBotDetector::$calls = 0;
    $this->reconfigure(['bandit.bots.detector' => CountingBotDetector::class]);
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'signup']);
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');
    $this->app['router']->middleware('web')->get('/both', fn () => Bandit::variant('hero').Bandit::variant('pricing').(Bandit::shows('hero', 'b') ? '!' : '?'));

    $this->visit('/both')->assertContent('by!');

    expect(CountingBotDetector::$calls)->toBe(1);
});

it('ignores a cookie sent as a list instead of a value', function () {
    Exceptions::fake();

    $this->call('GET', '/component', cookies: ['bandit' => ['hero.c'], 'bandit_vid' => ['x'], 'bandit_seen' => ['y']], server: ['HTTP_USER_AGENT' => self::BROWSER])
        ->assertOk()
        ->assertSee('BBB');

    Exceptions::assertNothingReported();
    expect($this->stats('b')['impressions'])->toBe(1);
});

final class CountingBotDetector implements BotDetector
{
    public static int $calls = 0;

    public function isBot(Request $request): bool
    {
        self::$calls++;

        return false;
    }
}

it('rewards a later experiment after one the visitor has no trial in', function () {
    // Both share the goal; the visitor only saw pricing, which comes after hero.
    Bandit::define('pricing', ['variants' => ['x', 'y'], 'goal' => 'signup']);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');
    $this->app['router']->middleware('web')->get('/pricing-only', fn () => Bandit::shows('pricing', 'y') ? 'y' : 'x');

    $this->visit('/pricing-only');
    $this->visit('/signup');

    expect($this->stats('y', 'pricing')['rewards'])->toBe(1)
        ->and($this->stats('b')['rewards'])->toBe(0);
});
