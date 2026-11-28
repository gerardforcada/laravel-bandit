<?php

namespace Forcada\Bandit\Events;

use Forcada\Bandit\Context;
use Forcada\Bandit\Contracts\EventLog;
use Forcada\Bandit\Experiment;

final class NullEventLog implements EventLog
{
    public function record(string $type, Experiment $experiment, string $variant, string $segment, Context $context, float $value = 1.0): void {}
}
