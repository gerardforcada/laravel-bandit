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
