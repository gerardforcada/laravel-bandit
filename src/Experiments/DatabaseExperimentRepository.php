<?php

namespace Forcada\Bandit\Experiments;

use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Models\Experiment as ExperimentModel;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Throwable;

/**
 * Experiments kept in the database, editable without a deploy. Rows are read through a
 * short-lived cache; a row that does not validate is reported and skipped.
 */
final class DatabaseExperimentRepository implements ExperimentRepository
{
    private const KEY = 'bandit:experiments';

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        private readonly Repository $cache,
        private readonly ExceptionHandler $exceptions,
        private readonly array $defaults,
        private readonly int $ttl,
    ) {}

    public function all(): array
    {
        $experiments = [];

        foreach ($this->rows() as $name => $definition) {
            try {
                $experiments[$name] = Experiment::fromArray($name, $definition, $this->defaults);
            } catch (Throwable $exception) {
                $this->exceptions->report($exception);
            }
        }

        return $experiments;
    }

    public function find(string $name): ?Experiment
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rows(): array
    {
        $load = fn () => ExperimentModel::query()->get()
            ->mapWithKeys(fn (ExperimentModel $row) => [
                $row->name => ['enabled' => $row->enabled] + (array) $row->definition,
            ])
            ->all();

        return $this->ttl < 1 ? $load() : $this->cache->remember(self::KEY, $this->ttl, $load);
    }
}
