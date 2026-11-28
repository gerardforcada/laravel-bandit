<?php

namespace Forcada\Bandit\Events;

use Forcada\Bandit\Clock;
use Forcada\Bandit\Context;
use Forcada\Bandit\Contracts\EventLog;
use Forcada\Bandit\Experiment;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Keeps one row per counted impression and reward, with the segment the visitor was in:
 * the context each result came with. Nothing identifying the visitor is stored.
 *
 * It is a record to analyse or export, not what the policies learn from, and it costs
 * one insert per counted event.
 */
final class DatabaseEventLog implements EventLog
{
    public const TABLE = 'bandit_events';

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly ?string $connection,
    ) {}

    public function record(string $type, Experiment $experiment, string $variant, string $segment, Context $context, float $value = 1.0): void
    {
        $this->connections->connection($this->connection)->table(self::TABLE)->insert([
            'experiment' => $experiment->name,
            'variant' => $variant,
            'segment' => $segment,
            'type' => $type,
            'value' => $value,
            'created_at' => Clock::now(),
        ]);
    }
}
