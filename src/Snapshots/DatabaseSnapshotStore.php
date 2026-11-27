<?php

namespace Forcada\Bandit\Snapshots;

use Forcada\Bandit\Clock;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Snapshot;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Keeps snapshots in the database, the one place every node shares, and reads them
 * through a short-lived cache that may be local to the node.
 */
final class DatabaseSnapshotStore implements SnapshotStore
{
    public const TABLE = 'bandit_snapshots';

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly ?string $connection,
        private readonly Repository $cache,
        private readonly int $ttl,
    ) {}

    public function get(string $experiment): ?Snapshot
    {
        if ($this->ttl < 1) {
            return $this->load($experiment);
        }

        $cached = $this->cache->get($this->key($experiment));

        if ($cached === null) {
            $cached = $this->load($experiment)?->toArray() ?? false;
            $this->cache->put($this->key($experiment), $cached, $this->ttl);
        }

        return $cached === false ? null : Snapshot::fromArray($cached);
    }

    public function put(Snapshot $snapshot): void
    {
        $this->table()->updateOrInsert(
            ['experiment' => $snapshot->experiment],
            ['snapshot' => json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'updated_at' => Clock::now()],
        );

        $this->cache->forget($this->key($snapshot->experiment));
    }

    private function load(string $experiment): ?Snapshot
    {
        $json = $this->table()->where('experiment', $experiment)->value('snapshot');

        return $json === null ? null : Snapshot::fromArray(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }

    private function key(string $experiment): string
    {
        return "bandit:snapshot:{$experiment}";
    }

    private function table(): Builder
    {
        return $this->connections->connection($this->connection)->table(self::TABLE);
    }
}
