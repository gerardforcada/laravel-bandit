<?php

namespace Forcada\Bandit\Snapshots;

use Forcada\Bandit\Bandit;
use Illuminate\Contracts\Filesystem\Factory;
use RuntimeException;

/**
 * Builds the public snapshots document and, when a disk is configured, writes it there,
 * so browsers and edge workers can read it from a CDN instead of the application.
 */
final class SnapshotPublisher
{
    public function __construct(
        private readonly Bandit $bandit,
        private readonly Factory $filesystems,
        private readonly ?string $disk,
        private readonly string $path,
    ) {}

    /**
     * The document served at /bandit/snapshots and written to the disk.
     */
    public function document(): string
    {
        return json_encode(['experiments' => (object) $this->bandit->snapshots()], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Write the document to the configured disk. Does nothing without one.
     */
    public function publish(): void
    {
        if ($this->disk === null) {
            return;
        }

        if (! $this->filesystems->disk($this->disk)->put($this->path, $this->document(), 'public')) {
            throw new RuntimeException("Could not write the snapshots to [{$this->path}] on disk [{$this->disk}].");
        }
    }
}
