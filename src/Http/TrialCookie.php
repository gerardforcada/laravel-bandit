<?php

namespace Forcada\Bandit\Http;

/**
 * Encodes the trials a visitor has open as "experiment.variant.until~...", sorted by
 * experiment, where until is the unix time the trial stops taking rewards. It lets a
 * repeat view be recognised without asking the trial store.
 */
final class TrialCookie
{
    private const ENTRY = '/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([0-9]{1,12})$/';

    /**
     * @param  array<string, array{variant: string, until: int}>  $trials  by experiment
     */
    public static function encode(array $trials): string
    {
        ksort($trials, SORT_STRING);
        $entries = [];

        foreach ($trials as $experiment => $trial) {
            $entries[] = "{$experiment}.{$trial['variant']}.{$trial['until']}";
        }

        return implode('~', $entries);
    }

    /**
     * @return array<string, array{variant: string, until: int}> by experiment
     */
    public static function decode(?string $value): array
    {
        $trials = [];

        foreach (explode('~', (string) $value) as $entry) {
            if (preg_match(self::ENTRY, $entry, $matches)) {
                $trials[$matches[1]] = ['variant' => $matches[2], 'until' => (int) $matches[3]];
            }
        }

        ksort($trials, SORT_STRING);

        return $trials;
    }
}
