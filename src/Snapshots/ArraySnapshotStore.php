<?php

namespace Forcada\Bandit\Snapshots;

use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Snapshot;

/**
 * In-memory store for tests and simulations.
 */
final class ArraySnapshotStore implements SnapshotStore
{
    /** @var array<string, Snapshot> */
    private array $snapshots = [];

    public function get(string $experiment): ?Snapshot
    {
        return $this->snapshots[$experiment] ?? null;
    }

    public function put(Snapshot $snapshot): void
    {
        $this->snapshots[$snapshot->experiment] = $snapshot;
    }
}
