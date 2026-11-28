<?php

namespace Forcada\Bandit\Stats;

use Illuminate\Contracts\Config\Repository;

/**
 * Resolves the "auto" settings of the stats storage from the cache store it would use.
 */
final class StatsConfig
{
    /**
     * Cache drivers that count in memory with atomic increments.
     */
    private const FAST = ['redis', 'memcached', 'apc', 'octane'];

    /**
     * Cache drivers whose data only the server's own requests can reach.
     */
    private const LOCAL = ['apc', 'octane', 'array'];

    /**
     * "buffered" when the buffer store counts in memory, "database" otherwise: buffering
     * in a store that writes to disk or a database costs more than it saves.
     */
    public static function driver(Repository $config): string
    {
        $driver = (string) $config->get('bandit.stats.driver', 'auto');

        if ($driver !== 'auto') {
            return $driver;
        }

        return in_array(self::storeDriver($config), self::FAST, true) ? 'buffered' : 'database';
    }

    /**
     * "request" when only the server's own requests can reach the buffer store, "command"
     * when it is shared and a command can do the writing.
     */
    public static function flush(Repository $config): string
    {
        $flush = (string) $config->get('bandit.stats.buffer.flush', 'auto');

        if ($flush !== 'auto') {
            return $flush;
        }

        return in_array(self::storeDriver($config), self::LOCAL, true) ? 'request' : 'command';
    }

    private static function storeDriver(Repository $config): ?string
    {
        $store = $config->get('bandit.stats.buffer.store') ?? $config->get('cache.default');

        return $config->get("cache.stores.{$store}.driver");
    }
}
