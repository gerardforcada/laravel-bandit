<?php

namespace Forcada\Bandit\Experiments;

use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Models\Experiment as ExperimentModel;
use Forcada\Bandit\Support\Memory;
use Forcada\Bandit\Support\RefreshingCache;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Throwable;

/**
 * Experiments kept in the database, editable without a deploy. Rows are read through
 * process memory and a cache; a row that does not validate is reported and skipped.
 */
final class DatabaseExperimentRepository implements ExperimentRepository
{
    private const KEY = 'bandit:experiments';

    private const BUILT = 'bandit:experiments:built';

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        private readonly RefreshingCache $cache,
        private readonly Memory $memory,
        private readonly ExceptionHandler $exceptions,
        private readonly array $defaults,
    ) {}

    public function all(): array
    {
        $rows = $this->cache->get(self::KEY, fn () => $this->rows());
        $built = $this->memory->get(self::BUILT);

        if (is_array($built) && $built['rows'] === $rows) {
            return $built['experiments'];
        }

        $experiments = [];

        foreach ($rows as $name => $definition) {
            try {
                $experiments[$name] = Experiment::fromArray($name, $definition, $this->defaults);
            } catch (Throwable $exception) {
                $this->exceptions->report($exception);
            }
        }

        $this->memory->put(self::BUILT, ['rows' => $rows, 'experiments' => $experiments]);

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
        return ExperimentModel::query()->get()
            ->mapWithKeys(fn (ExperimentModel $row) => [
                $row->name => ['enabled' => $row->enabled] + (array) $row->definition,
            ])
            ->all();
    }
}
