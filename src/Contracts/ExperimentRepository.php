<?php

namespace Forcada\Bandit\Contracts;

use Forcada\Bandit\Experiment;

interface ExperimentRepository
{
    /**
     * @return array<string, Experiment> keyed by name
     */
    public function all(): array;

    public function find(string $name): ?Experiment;
}
