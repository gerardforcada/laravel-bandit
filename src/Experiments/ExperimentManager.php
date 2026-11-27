<?php

namespace Forcada\Bandit\Experiments;

use Closure;
use Forcada\Bandit\Contracts\ExperimentRepository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Resolves the configured experiment repository and lets applications add their own.
 */
final class ExperimentManager
{
    /** @var array<string, Closure(Container): ExperimentRepository> */
    private array $creators = [];

    private ?ExperimentRepository $repository = null;

    public function __construct(
        private readonly Container $container,
        private readonly string $driver,
    ) {}

    /**
     * @param  Closure(Container): ExperimentRepository  $creator
     */
    public function extend(string $driver, Closure $creator): void
    {
        $this->creators[$driver] = $creator;
        $this->repository = null;
    }

    public function repository(): ExperimentRepository
    {
        return $this->repository ??= match (true) {
            isset($this->creators[$this->driver]) => $this->creators[$this->driver]($this->container),
            $this->driver === 'config' => $this->container->make(ConfigExperimentRepository::class),
            $this->driver === 'database' => $this->container->make(DatabaseExperimentRepository::class),
            default => throw new InvalidArgumentException("Unknown experiments driver [{$this->driver}]."),
        };
    }
}
