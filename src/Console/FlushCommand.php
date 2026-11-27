<?php

namespace Forcada\Bandit\Console;

use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Stats\BufferedStatsStore;
use Illuminate\Console\Command;

final class FlushCommand extends Command
{
    protected $signature = 'bandit:flush';

    protected $description = 'Move the buffered results this process can reach to the database';

    public function handle(StatsStore $stats): int
    {
        if ($stats instanceof BufferedStatsStore) {
            $stats->flush();
        }

        return self::SUCCESS;
    }
}
