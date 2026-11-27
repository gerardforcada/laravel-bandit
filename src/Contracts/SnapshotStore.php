<?php

namespace Forcada\Bandit\Contracts;

use Forcada\Bandit\Snapshot;

interface SnapshotStore
{
    public function get(string $experiment): ?Snapshot;

    public function put(Snapshot $snapshot): void;
}
