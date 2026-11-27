<?php

namespace Forcada\Bandit;

use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Policies\PolicyRegistry;
use Forcada\Bandit\Stats\StatsAggregator;

/**
 * Runs the learner of every experiment and stores the resulting snapshots.
 */
final class Trainer
{
    public function __construct(
        private readonly ExperimentRepository $experiments,
        private readonly StatsAggregator $aggregator,
        private readonly PolicyRegistry $policies,
        private readonly SnapshotStore $snapshots,
    ) {}

    /**
     * @return list<Snapshot>
     */
    public function run(?string $only = null): array
    {
        $now = Clock::now();
        $snapshots = [];

        foreach ($this->experiments->all() as $experiment) {
            if ($only !== null && $experiment->name !== $only) {
                continue;
            }

            $snapshot = $this->policies->learner($experiment)->learn(
                $experiment,
                $this->aggregator->aggregate($experiment, $now),
                $now,
            );

            $this->snapshots->put($snapshot);
            $snapshots[] = $snapshot;
        }

        return $snapshots;
    }
}
