<?php

namespace Forcada\Bandit\Bots;

use Forcada\Bandit\Contracts\BotDetector;
use Illuminate\Http\Request;
use Jaybizzle\CrawlerDetect\CrawlerDetect;

final class CrawlerDetectDetector implements BotDetector
{
    public function isBot(Request $request): bool
    {
        return (new CrawlerDetect($request->server->all(), $request->userAgent()))->isCrawler();
    }
}
