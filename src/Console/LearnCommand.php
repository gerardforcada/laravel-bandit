<?php

namespace Forcada\Bandit\Console;

use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\Snapshots\SnapshotPublisher;
use Forcada\Bandit\Stats\BufferedStatsStore;
use Forcada\Bandit\Trainer;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Sleep;
use Throwable;

final class LearnCommand extends Command
{
    protected $signature = 'bandit:learn
        {experiment? : Only learn this experiment}
        {--every= : Keep running and learn again every this many seconds}';

    protected $description = 'Recompute the traffic share of every variant from the results so far';

    private bool $running = true;

    public function handle(Trainer $trainer, StatsStore $stats, SnapshotPublisher $publisher, ExceptionHandler $exceptions): int
    {
        if ($this->option('every') === null) {
            $this->learn($trainer, $stats, $publisher);

            return self::SUCCESS;
        }

        $seconds = max((int) $this->option('every'), 1);

        // Laravel registers the handler only where signals are available.
        $this->trap(fn () => [SIGTERM, SIGINT], function (): void {
            $this->running = false;
        });

        // A long-lived process outlives database hiccups: report and try again next time.
        while ($this->running) {
            try {
                $this->learn($trainer, $stats, $publisher);
            } catch (Throwable $exception) {
                $exceptions->report($exception);
            }

            Sleep::for($seconds)->seconds();
        }

        return self::SUCCESS;
    }

    private function learn(Trainer $trainer, StatsStore $stats, SnapshotPublisher $publisher): void
    {
        if ($stats instanceof BufferedStatsStore) {
            $stats->flush();
        }

        foreach ($trainer->run($this->argument('experiment')) as $snapshot) {
            $this->line($snapshot->experiment.': '.$this->describe($snapshot));
        }

        $publisher->publish();
    }

    private function describe(Snapshot $snapshot): string
    {
        if ($snapshot->type === Snapshot::LINEAR) {
            $unproven = array_keys(array_filter($snapshot->payload['variants'], fn (array $model) => ! $model['proven']));

            return 'model per variant'.($unproven === [] ? '' : ', still proving '.implode(', ', $unproven));
        }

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
