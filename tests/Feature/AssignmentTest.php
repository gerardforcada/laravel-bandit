<?php

use Forcada\Bandit\Contracts\BotDetector;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\UnknownExperiment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;

const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

it('splits visitors evenly and counts them before the learner has run', function () {
    $seen = [];

    for ($i = 0; $i < 90; $i++) {
        $response = $this->visit('/component', visitor: null);
        $seen[substr($this->cookie($response), -1)] = true;
    }

    expect(array_keys($seen))->toEqualCanonicalizing(['a', 'b', 'c'])
        ->and($this->stats('a')['impressions'] + $this->stats('b')['impressions'] + $this->stats('c')['impressions'])->toBe(90);
});

it('assigns a variant and remembers it in cookies', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $response = $this->visit('/variant', visitor: null);

    $response->assertOk()->assertContent('b');
    expect($this->cookie($response))->toBe('hero.b')
        ->and($this->cookie($response, 'bandit_vid'))->toBeNull();

    $cookie = $response->getCookie('bandit', false);
    expect($cookie->isHttpOnly())->toBeFalse()->and($cookie->getSameSite())->toBe('lax');
});

it('gives the visitor an id once there is something to count', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $response = $this->visit('/component', visitor: null);

    expect($this->cookie($response, 'bandit_vid'))->toMatch('/^[0-9a-f-]{36}$/')
        ->and($response->getCookie('bandit_vid', false)->isHttpOnly())->toBeFalse()
        ->and($this->stats('b')['impressions'])->toBe(1);
});

it('assigns after a first learning run without data', function () {
    $this->learn();

    $seen = [];

    for ($i = 0; $i < 60; $i++) {
        $seen[$this->visit('/variant', visitor: null)->getContent()] = true;
    }

    expect(array_keys($seen))->toEqualCanonicalizing(['a', 'b', 'c']);
});

it('keeps the variant a visitor already holds', function () {
    $this->weights(['a' => 1, 'b' => 0, 'c' => 0]);

    $response = $this->visit('/variant', ['hero' => 'c']);

    $response->assertContent('c');
    expect($this->cookie($response))->toBeNull();
});

it('keeps assignments of other experiments in the cookie', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $response = $this->visit('/variant', ['pricing' => 'x']);

    expect($this->cookie($response))->toBe('hero.b~pricing.x');
});

it('reassigns a visitor whose variant was retired', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0], ['c' => 'retired']);

    $response = $this->visit('/variant', ['hero' => 'c']);

    $response->assertContent('b');
    expect($this->cookie($response))->toBe('hero.b');
});

it('reassigns a visitor holding a variant that no longer exists', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $this->visit('/variant', ['hero' => 'removed'])->assertContent('b');
});

it('follows the weights', function () {
    $this->weights(['a' => 0.2, 'b' => 0.8, 'c' => 0]);
    $counts = ['a' => 0, 'b' => 0, 'c' => 0];

    for ($i = 0; $i < 400; $i++) {
        $counts[$this->visit('/variant', visitor: null)->getContent()]++;
    }

    expect($counts['c'])->toBe(0)
        ->and($counts['b'] / 400)->toEqualWithDelta(0.8, 0.07);
});

it('renders the control everywhere when switched off', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->reconfigure(['bandit.enabled' => false]);

    $response = $this->visit('/component', ['hero' => 'b'], visitor: null);

    $response->assertSee('AAA')->assertDontSee('BBB');
    expect($this->cookie($response))->toBeNull()
        ->and($this->cookie($response, 'bandit_vid'))->toBeNull()
        ->and($this->stats('a')['impressions'])->toBe(0);
});

it('renders the control of an experiment that is switched off', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'other', control: 'x');
    $this->reconfigure(['bandit.experiments.definitions' => [
        'hero' => ['variants' => ['a', 'b', 'c'], 'goal' => 'signup', 'enabled' => 'false'],
        'other' => ['variants' => ['x', 'y'], 'goal' => 'signup'],
    ]]);

    $response = $this->visit('/component', ['hero' => 'b']);

    $response->assertSee('AAA');
    expect($this->stats('a')['impressions'])->toBe(0)
        ->and(Bandit::variant('other'))->toBe('y');
});

it('gives bots the control and counts nothing', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);

    $response = $this->visit('/component', visitor: null, agent: GOOGLEBOT);

    $response->assertSee('AAA');
    expect($this->cookie($response))->toBeNull()
        ->and($this->cookie($response, 'bandit_vid'))->toBeNull()
        ->and($this->stats('a')['impressions'])->toBe(0);
});

it('treats bots as visitors when exclusion is off', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->reconfigure(['bandit.bots.exclude' => false]);

    $this->visit('/component', agent: GOOGLEBOT)->assertSee('BBB');
    expect($this->stats('b')['impressions'])->toBe(1);
});

it('accepts a custom bot detector', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->reconfigure(['bandit.bots.detector' => EveryoneIsABot::class]);

    $this->visit('/variant')->assertContent('a');
});

it('throws for an unknown experiment', function () {
    Bandit::variant('nope');
})->throws(UnknownExperiment::class);

it('returns the fallback for an unknown experiment when given one', function () {
    Exceptions::fake();

    expect(Bandit::variant('nope', 'plain'))->toBe('plain');
});

it('serves the control and reports when storage fails', function () {
    Exceptions::fake();

    $this->app->instance(SnapshotStore::class, new class implements SnapshotStore
    {
        public function get(string $experiment): ?Snapshot
        {
            throw new RuntimeException('storage is down');
        }

        public function put(Snapshot $snapshot): void {}
    });

    $this->visit('/component')->assertOk()->assertSee('AAA');

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'storage is down');
});

it('registers experiments in code', function () {
    Bandit::define('pricing', ['variants' => ['monthly', 'yearly'], 'goal' => 'purchase']);
    $this->weights(['monthly' => 0, 'yearly' => 1], experiment: 'pricing', control: 'monthly');

    expect(Bandit::variant('pricing'))->toBe('yearly');
});

it('returns the assignments of several experiments', function () {
    Bandit::define('pricing', ['variants' => ['monthly', 'yearly'], 'goal' => 'purchase']);
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->weights(['monthly' => 0, 'yearly' => 1], experiment: 'pricing', control: 'monthly');

    expect(Bandit::assignments())->toBe(['hero' => 'b', 'pricing' => 'yearly'])
        ->and(Bandit::assignments(['hero']))->toBe(['hero' => 'b'])
        ->and(Bandit::cacheKey())->toBe('hero.b~pricing.yearly');
});

final class EveryoneIsABot implements BotDetector
{
    public function isBot(Request $request): bool
    {
        return true;
    }
}

it('does not report asking for an unknown experiment', function () {
    Exceptions::fake();

    try {
        Bandit::variant('nope');
    } catch (UnknownExperiment $exception) {
        expect($exception->getMessage())->toBe('Unknown experiment [nope].');
    }

    Exceptions::assertNothingReported();
});

it('is switched off by any false value', function (mixed $value) {
    $this->reconfigure(['bandit.enabled' => $value]);

    expect(Bandit::enabled())->toBeFalse();
})->with([false, 0, '', null]);

it('is switched on by default', function () {
    expect(Bandit::enabled())->toBeTrue();
});

it('lists the published experiments by name', function () {
    Bandit::define('zeta', ['variants' => ['x', 'y'], 'goal' => 'g']);
    Bandit::define('alpha', ['variants' => ['x', 'y'], 'goal' => 'g']);

    expect(array_keys(Bandit::snapshots()))->toBe(['alpha', 'hero', 'zeta']);
});

it('tells whether the visitor holds a variant without counting anything', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->app['router']->middleware('web')->get('/is', fn () => json_encode([Bandit::is('hero', 'b'), Bandit::is('hero', 'a'), Bandit::shows('hero', 'a')]));

    $this->visit('/is')->assertContent('[true,false,false]');

    expect($this->stats('a')['impressions'] + $this->stats('b')['impressions'])->toBe(0);
});

it('counts nothing for an experiment the visitor was never given a variant of', function () {
    $this->weights(['a' => 0, 'b' => 1, 'c' => 0]);
    $this->app['router']->middleware('web')->get('/impression-only', function () {
        Bandit::impression('hero');

        return 'ok';
    });

    $response = $this->visit('/impression-only', visitor: null);

    expect($this->stats('b')['impressions'])->toBe(0)
        ->and($this->cookie($response, 'bandit_vid'))->toBeNull();
});
