<?php

namespace Forcada\Bandit\Selectors;

use Forcada\Bandit\Contracts\Selector;
use Forcada\Bandit\Snapshot;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class SelectorRegistry
{
    /**
     * @param  array<string, class-string<Selector>>  $selectors  snapshot type => class
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $selectors,
    ) {}

    public function for(Snapshot $snapshot): Selector
    {
        $class = $this->selectors[$snapshot->type]
            ?? throw new InvalidArgumentException("No selector for snapshot type [{$snapshot->type}].");

        return $this->container->make($class);
    }
}
