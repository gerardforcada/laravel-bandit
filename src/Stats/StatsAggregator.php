<?php

namespace Forcada\Bandit\Stats;

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Experiment;

/**
 * Adds an experiment's buckets up into results per segment and variant, applying its
 * window and half-life.
 */
final class StatsAggregator
{
    public function __construct(private readonly StatsStore $store) {}

    /**
     * @return array<string, array<string, ArmStats>> segment => variant => results
     */
    public function aggregate(Experiment $experiment, int $now): array
    {
        $since = $experiment->statsWindow !== null ? $now - $experiment->statsWindow : null;
        $stats = [];

        foreach ($this->store->buckets($experiment->name, $since) as $bucket) {
            $weight = $experiment->halfLife !== null
                ? 0.5 ** (max($now - $bucket->start, 0) / $experiment->halfLife)
                : 1.0;

            $stats[$bucket->segment][$bucket->variant] = ($stats[$bucket->segment][$bucket->variant] ?? new ArmStats)
                ->plus($bucket->stats, $weight);
        }

        return $stats;
    }
}
