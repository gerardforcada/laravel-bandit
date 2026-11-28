<?php

namespace Forcada\Bandit\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static string variant(string $experiment, ?string $fallback = null)
 * @method static bool is(string $experiment, string $variant, ?string $fallback = null)
 * @method static bool shows(string $experiment, string $variant, ?string $fallback = null)
 * @method static void impression(string $experiment)
 * @method static void reward(string $goal, float $value = 1.0)
 * @method static array<string, string> assignments(list<string>|null $experiments = null)
 * @method static string cacheKey()
 * @method static bool cacheable()
 * @method static list<\Symfony\Component\HttpFoundation\Cookie> cookies()
 * @method static string marker(string $experiment, ?string $variant = null)
 * @method static array<string, array<string, mixed>> snapshots()
 * @method static void define(string $name, array<string, mixed> $definition)
 * @method static void extend(string $driver, \Closure $creator)
 * @method static void resolveAttributesUsing(?\Closure $resolver)
 * @method static array<string, mixed> attributes()
 * @method static bool enabled()
 *
 * @see \Forcada\Bandit\Bandit
 */
class Bandit extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Forcada\Bandit\Bandit::class;
    }
}
