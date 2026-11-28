<?php

use Forcada\Bandit\Facades\Bandit;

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
