<?php

namespace Forcada\Bandit\Contracts;

use Forcada\Bandit\Context;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Snapshot;

/**
 * The request-path half of a policy: chooses a variant from a snapshot.
 */
interface Selector
{
    /**
     * @param  float  $random  Uniform number in [0, 1).
     */
    public function select(Snapshot $snapshot, Experiment $experiment, Context $context, float $random): string;

    /**
     * Whether a variant a visitor already holds may still be served.
     */
    public function serves(Snapshot $snapshot, Experiment $experiment, Context $context, string $variant): bool;
}
