<?php

namespace Forcada\Bandit\Contracts;

use Forcada\Bandit\Context;
use Forcada\Bandit\Experiment;

/**
 * Receives every impression and reward together with the context it happened under.
 */
interface EventLog
{
    public const IMPRESSION = 'impression';

    public const REWARD = 'reward';

    public function record(string $type, Experiment $experiment, string $variant, Context $context, float $value = 1.0): void;
}
