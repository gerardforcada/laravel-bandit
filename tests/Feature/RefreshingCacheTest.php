<?php

use Forcada\Bandit\Support\Memory;
use Forcada\Bandit\Support\RefreshingCache;
use Illuminate\Support\Facades\Cache;

function refreshing(int $ttl = 30, ?Memory $memory = null): RefreshingCache
{
    return new RefreshingCache(Cache::store(), $memory ?? new Memory, $ttl);
}

it('loads once and then answers from memory', function () {
    $cache = refreshing();
    $loads = 0;
    $load = function () use (&$loads) {
        return ['n' => ++$loads];
    };

    expect($cache->get('k', $load))->toBe(['n' => 1])
        ->and($cache->get('k', $load))->toBe(['n' => 1]);

    Cache::flush();

    expect($cache->get('k', $load))->toBe(['n' => 1])->and($loads)->toBe(1);
});

it('shares what it loaded with other processes through the cache store', function () {
    refreshing()->get('k', fn () => 'first');

    expect(refreshing()->get('k', fn () => 'second'))->toBe('first');
});

it('reloads once the value is stale', function () {
    $cache = refreshing();
    $cache->get('k', fn () => 'old');
    $this->travel(31)->seconds();

    expect($cache->get('k', fn () => 'new'))->toBe('new')
        ->and(refreshing()->get('k', fn () => 'other'))->toBe('new');
});

it('serves the stale value while another process is reloading it', function () {
    refreshing()->get('k', fn () => 'old');
    $this->travel(31)->seconds();
    Cache::add('k:refreshing', 1, 10);

    expect(refreshing()->get('k', fn () => 'new'))->toBe('old');

    $this->travel(11)->seconds();

    expect(refreshing()->get('k', fn () => 'new'))->toBe('new');
});

it('serves the stale value when the source fails', function () {
    refreshing()->get('k', fn () => 'old');
    $this->travel(31)->seconds();

    expect(refreshing()->get('k', fn () => throw new RuntimeException('down')))->toBe('old');
});

it('fails when the source fails and nothing was ever loaded', function () {
    refreshing()->get('k', fn () => throw new RuntimeException('down'));
})->throws(RuntimeException::class, 'down');

it('remembers a missing value too', function () {
    $cache = refreshing();
    $loads = 0;
    $load = function () use (&$loads) {
        $loads++;

        return false;
    };

    $cache->get('k', $load);
    refreshing()->get('k', $load);

    expect($loads)->toBe(1);
});

it('forgets a value everywhere', function () {
    $cache = refreshing();
    $cache->get('k', fn () => 'old');
    $cache->forget('k');

    expect($cache->get('k', fn () => 'new'))->toBe('new');
});

it('goes straight to the source without a ttl', function () {
    $cache = refreshing(0);
    $cache->get('k', fn () => 'old');

    expect($cache->get('k', fn () => 'new'))->toBe('new');
});

it('answers from its own memory after loading', function () {
    $cache = refreshing();
    $cache->get('k', fn () => 'loaded');
    Cache::flush();

    expect($cache->get('k', fn () => 'again'))->toBe('loaded');
});

it('answers from its own memory after reading what another process loaded', function () {
    refreshing()->get('k', fn () => 'theirs');
    $cache = refreshing();
    $cache->get('k', fn () => 'mine');
    Cache::flush();

    expect($cache->get('k', fn () => 'again'))->toBe('theirs');
});

it('is stale from the second its ttl ends', function () {
    $this->travelTo('2026-11-27 10:00:00');
    refreshing(30)->get('k', fn () => 'old');

    $this->travelTo('2026-11-27 10:00:29');
    expect(refreshing(30)->get('k', fn () => 'new'))->toBe('old');

    $this->travelTo('2026-11-27 10:00:30');
    expect(refreshing(30)->get('k', fn () => 'new'))->toBe('new');
});

it('lets the next reload happen as soon as one has finished', function () {
    $this->travelTo('2026-11-27 10:00:00');
    refreshing(3)->get('k', fn () => 'first');

    $this->travelTo('2026-11-27 10:00:04');
    expect(refreshing(3)->get('k', fn () => 'second'))->toBe('second');

    // Stale again four seconds later, well inside the time a reload may take.
    $this->travelTo('2026-11-27 10:00:08');
    expect(refreshing(3)->get('k', fn () => 'third'))->toBe('third');
});

it('caches with a ttl of one second', function () {
    $this->travelTo('2026-11-27 10:00:00');
    refreshing(1)->get('k', fn () => 'old');

    expect(refreshing(1)->get('k', fn () => 'new'))->toBe('old');
});

it('stores nothing without a ttl', function () {
    $memory = new Memory;
    refreshing(0, $memory)->get('k', fn () => 'value');

    expect(Cache::get('k'))->toBeNull()->and($memory->get('k'))->toBeNull();
});

it('ignores a cached entry that is not one of its own', function () {
    Cache::put('k', 'something else', 60);
    Cache::put('j', ['fresh_until' => 4102444800], 60);

    expect(refreshing()->get('k', fn () => 'loaded'))->toBe('loaded')
        ->and(refreshing()->get('j', fn () => 'loaded'))->toBe('loaded');
});

it('keeps a stale value for an hour past its ttl', function () {
    $this->travelTo('2026-11-27 10:00:00');
    refreshing(30)->get('k', fn () => 'old');

    $this->travelTo('2026-11-27 11:00:29');
    expect(refreshing(30)->get('k', fn () => throw new RuntimeException('down')))->toBe('old');

    $this->travelTo('2026-11-27 11:00:30');
    expect(fn () => refreshing(30)->get('k', fn () => throw new RuntimeException('down')))->toThrow(RuntimeException::class);
});
