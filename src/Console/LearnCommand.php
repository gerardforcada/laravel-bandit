<?php

namespace Forcada\Bandit\Console;

use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\Stats\BufferedStatsStore;
use Forcada\Bandit\Trainer;
use Illuminate\Console\Command;

final class LearnCommand extends Command
{
    protected $signature = 'bandit:learn {experiment? : Only learn this experiment}';

    protected $description = 'Recompute the traffic share of every variant from the results so far';

    public function handle(Trainer $trainer, StatsStore $stats): int
    {
        if ($stats instanceof BufferedStatsStore) {
            $stats->flush();
        }

        foreach ($trainer->run($this->argument('experiment')) as $snapshot) {
            $this->line($snapshot->experiment.': '.$this->describe($snapshot));
        }

        return self::SUCCESS;
    }

    private function describe(Snapshot $snapshot): string
    {
        if ($snapshot->type !== Snapshot::WEIGHTS) {
            return $snapshot->type;
        }

        $parts = [];

        foreach ($snapshot->payload[Snapshot::ALL] ?? [] as $variant => $entry) {
            $parts[] = sprintf('%s %.1f%%%s', $variant, $entry['weight'] * 100, $entry['status'] === 'active' ? '' : " ({$entry['status']})");
        }

        return implode(', ', $parts);
    }
}
