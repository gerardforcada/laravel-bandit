<?php

namespace Forcada\Bandit\Experiments;

use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Experiment;

/**
 * Experiments written in the config file or registered in code.
 */
final class ConfigExperimentRepository implements ExperimentRepository
{
    /** @var array<string, Experiment>|null */
    private ?array $experiments = null;

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        private array $definitions,
        private readonly array $defaults,
    ) {}

    /**
     * @param  array<string, mixed>  $definition
     */
    public function define(string $name, array $definition): void
    {
        $this->definitions[$name] = $definition;
        $this->experiments = null;
    }

    public function all(): array
    {
        if ($this->experiments === null) {
            $this->experiments = [];

            foreach ($this->definitions as $name => $definition) {
                $this->experiments[$name] = Experiment::fromArray($name, $definition, $this->defaults);
            }
        }

        return $this->experiments;
    }

    public function find(string $name): ?Experiment
    {
        return $this->all()[$name] ?? null;
    }
}
