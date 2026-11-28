<?php

namespace Forcada\Bandit\Contracts;

use Forcada\Bandit\Context;
use Forcada\Bandit\Experiment;

/**
 * Receives every counted impression and reward with the segment it belongs to. For a
 * reward that is the segment its impression was counted in, wherever the reward came from.
 */
interface EventLog
{
    public const IMPRESSION = 'impression';

    public const REWARD = 'reward';

    public function record(string $type, Experiment $experiment, string $variant, string $segment, Context $context, float $value = 1.0): void;
}
