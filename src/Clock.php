<?php

namespace Forcada\Bandit;

use Illuminate\Support\Carbon;

final class Clock
{
    public static function now(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
