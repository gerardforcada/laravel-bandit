<?php

namespace Forcada\Bandit\Support;

use Closure;
use Forcada\Bandit\Clock;
use Illuminate\Contracts\Cache\Repository;
use Throwable;

/**
 * Reads slow-changing data through process memory and a cache store.
 *
 * A value is fresh for the ttl. Once it is stale, one caller reloads it while the others
 * keep getting the stale value, so an expiry never sends every request to the source at
 * once. If the source fails, the stale value keeps being served.
 */
final class RefreshingCache
{
    private const REFRESH_SECONDS = 10;

    private const STALE_SECONDS = 3600;

    public function __construct(
        private readonly Repository $cache,
        private readonly Memory $memory,
        private readonly int $ttl,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $load
     * @return T
     */
    public function get(string $key, Closure $load): mixed
    {
        if ($this->ttl < 1) {
            return $load();
        }

        $now = Clock::now();
        $entry = $this->memory->get($key);

        if ($this->fresh($entry, $now)) {
            return $entry['value'];
        }

        $entry = $this->cache->get($key);

        if ($this->fresh($entry, $now)) {
            $this->memory->put($key, $entry);

            return $entry['value'];
        }

        $stale = is_array($entry) && array_key_exists('value', $entry);

        if ($stale && ! $this->cache->add("{$key}:refreshing", 1, self::REFRESH_SECONDS)) {
            return $entry['value'];
        }

        try {
            $value = $load();
        } catch (Throwable $exception) {
            if ($stale) {
                return $entry['value'];
            }

            throw $exception;
        }

        $entry = ['value' => $value, 'fresh_until' => $now + $this->ttl];

        $this->cache->put($key, $entry, $this->ttl + self::STALE_SECONDS);
        $this->cache->forget("{$key}:refreshing");
        $this->memory->put($key, $entry);

        return $value;
    }

    public function forget(string $key): void
    {
        $this->cache->forget($key);
        $this->memory->forget($key);
    }

    private function fresh(mixed $entry, int $now): bool
    {
        return is_array($entry) && array_key_exists('value', $entry) && $now < ($entry['fresh_until'] ?? 0);
    }
}
