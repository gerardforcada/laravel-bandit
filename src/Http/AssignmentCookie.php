<?php

namespace Forcada\Bandit\Http;

/**
 * Encodes assignments as "experiment.variant~experiment.variant", sorted by experiment.
 * Visitors holding the same variants hold the same value, so it works as a cache key,
 * and no character in it needs escaping in a cookie.
 */
final class AssignmentCookie
{
    private const PAIR = '/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/';

    /**
     * @param  array<string, string>  $assignments  experiment => variant
     */
    public static function encode(array $assignments): string
    {
        ksort($assignments, SORT_STRING);
        $pairs = [];

        foreach ($assignments as $experiment => $variant) {
            $pairs[] = "{$experiment}.{$variant}";
        }

        return implode('~', $pairs);
    }

    /**
     * @return array<string, string> experiment => variant
     */
    public static function decode(?string $value): array
    {
        $assignments = [];

        foreach (explode('~', (string) $value) as $pair) {
            if (preg_match(self::PAIR, $pair, $matches)) {
                $assignments[$matches[1]] = $matches[2];
            }
        }

        ksort($assignments, SORT_STRING);

        return $assignments;
    }
}
