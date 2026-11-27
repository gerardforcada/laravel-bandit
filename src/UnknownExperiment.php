<?php

namespace Forcada\Bandit;

use InvalidArgumentException;

final class UnknownExperiment extends InvalidArgumentException
{
    public function __construct(string $name)
    {
        parent::__construct("Unknown experiment [{$name}].");
    }
}
