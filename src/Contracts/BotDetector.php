<?php

namespace Forcada\Bandit\Contracts;

use Illuminate\Http\Request;

interface BotDetector
{
    public function isBot(Request $request): bool;
}
