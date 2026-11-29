<?php

use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Experiments\ConfigExperimentRepository;
use Forcada\Bandit\Experiments\DatabaseExperimentRepository;
use Forcada\Bandit\Experiments\ExperimentManager;
use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Models\Experiment as ExperimentModel;
use Forcada\Bandit\RewardType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

it('reads experiments from the config file with the defaults applied', function () {
    $this->reconfigure(['bandit.defaults.attribution_window' => 120, 'bandit.defaults.rules.winner_above' => 0.9]);

    $repository = $this->app->make(ExperimentRepository::class);
    $hero = $repository->find('hero');

    expect($repository)->toBeInstanceOf(ConfigExperimentRepository::class)
        ->and(array_keys($repository->all()))->toBe(['hero'])
        ->and($hero->variants)->toBe(['a', 'b', 'c'])
        ->and($hero->window)->toBe(120)
        ->and($hero->winnerAbove)->toBe(0.9)
        ->and($repository->find('nope'))->toBeNull();
});

it('reads experiments from the database', function () {
    $this->reconfigure(['bandit.experiments.driver' => 'database']);

    ExperimentModel::create(['name' => 'pricing', 'definition' => [
        'variants' => ['monthly', 'yearly'], 'control' => 'yearly', 'goal' => 'purchase', 'reward' => 'numeric',
    ]]);
    ExperimentModel::create(['name' => 'paused', 'enabled' => false, 'definition' => ['variants' => ['x', 'y'], 'goal' => 'signup']]);

    $repository = $this->app->make(ExperimentRepository::class);

    expect($repository)->toBeInstanceOf(DatabaseExperimentRepository::class)
        ->and(array_keys($repository->all()))->toBe(['pricing', 'paused'])
        ->and($repository->find('pricing')->control)->toBe('yearly')
        ->and($repository->find('pricing')->reward)->toBe(RewardType::Numeric)
        ->and($repository->find('pricing')->enabled)->toBeTrue()
        ->and($repository->find('paused')->enabled)->toBeFalse()
        ->and($repository->find('hero'))->toBeNull();
});

it('switches a database experiment off without a deploy', function () {
    $this->reconfigure(['bandit.experiments.driver' => 'database']);
    $row = ExperimentModel::create(['name' => 'pricing', 'definition' => ['variants' => ['x', 'y'], 'goal' => 'signup']]);
    $this->weights(['x' => 0, 'y' => 1], experiment: 'pricing', control: 'x');

    expect(Bandit::variant('pricing'))->toBe('y');

    $row->update(['enabled' => false]);

    expect(Bandit::variant('pricing'))->toBe('x');
});

it('notices database changes when the cache expires', function () {
    $this->reconfigure(['bandit.experiments.driver' => 'database', 'bandit.cache.ttl' => 30]);
    $row = ExperimentModel::create(['name' => 'pricing', 'definition' => ['variants' => ['x', 'y'], 'goal' => 'signup']]);
    $repository = $this->app->make(ExperimentRepository::class);

    expect($repository->find('pricing')->enabled)->toBeTrue();

    $row->update(['enabled' => false]);
    DB::enableQueryLog();

    expect($repository->find('pricing')->enabled)->toBeTrue()->and(DB::getQueryLog())->toBeEmpty();

    $this->travel(31)->seconds();

    expect($repository->find('pricing')->enabled)->toBeFalse();
});

it('skips and reports a database experiment that does not validate', function () {
    Exceptions::fake();
    $this->reconfigure(['bandit.experiments.driver' => 'database']);

    ExperimentModel::create(['name' => 'broken', 'definition' => ['variants' => [], 'goal' => 'signup']]);
    ExperimentModel::create(['name' => 'fine', 'definition' => ['variants' => ['x'], 'goal' => 'signup']]);

    expect(array_keys($this->app->make(ExperimentRepository::class)->all()))->toBe(['fine']);

    Exceptions::assertReported(InvalidArgumentException::class);
});

it('accepts custom experiment drivers', function () {
    $this->reconfigure(['bandit.experiments.driver' => 'fixed']);

    Bandit::extend('fixed', fn () => new class implements ExperimentRepository
    {
        public function all(): array
        {
            return ['fixed' => new Experiment('fixed', ['one', 'two'], 'two', 'goal')];
        }

        public function find(string $name): ?Experiment
        {
            return $this->all()[$name] ?? null;
        }
    });

    $this->weights(['one' => 0, 'two' => 1], experiment: 'fixed', control: 'two');

    expect(Bandit::variant('fixed'))->toBe('two');
});

it('rejects an unknown experiments driver', function () {
    $this->reconfigure(['bandit.experiments.driver' => 'nope']);
    $this->app->make(ExperimentRepository::class);
})->throws(InvalidArgumentException::class);

it('builds the database experiments once while the rows stay the same', function () {
    $this->reconfigure(['bandit.experiments.driver' => 'database', 'bandit.cache.ttl' => 30]);
    ExperimentModel::create(['name' => 'pricing', 'definition' => ['variants' => ['x', 'y'], 'goal' => 'signup']]);
    $repository = $this->app->make(ExperimentRepository::class);

    $first = $repository->find('pricing');

    expect($repository->find('pricing'))->toBe($first)
        ->and($repository->all()['pricing'])->toBe($first);
});

it('gives the model real booleans and arrays', function () {
    $on = ExperimentModel::create(['name' => 'on', 'definition' => ['variants' => ['x'], 'goal' => 'g']])->fresh();
    $off = ExperimentModel::create(['name' => 'off', 'enabled' => 0, 'definition' => ['variants' => ['x'], 'goal' => 'g']])->fresh();

    expect($on->enabled)->toBeTrue()
        ->and($off->enabled)->toBeFalse()
        ->and($on->definition)->toBe(['variants' => ['x'], 'goal' => 'g']);
});

it('skips a database experiment whose definition is empty', function () {
    Exceptions::fake();
    $this->reconfigure(['bandit.experiments.driver' => 'database']);
    DB::table('bandit_experiments')->insert(['name' => 'hollow', 'enabled' => 1, 'definition' => 'null']);
    ExperimentModel::create(['name' => 'fine', 'definition' => ['variants' => ['x'], 'goal' => 'signup']]);

    expect(array_keys($this->app->make(ExperimentRepository::class)->all()))->toBe(['fine']);

    Exceptions::assertReported(InvalidArgumentException::class);
});

it('resolves the experiment repository once', function () {
    $manager = $this->app->make(ExperimentManager::class);

    expect($manager->repository())->toBe($manager->repository())
        ->and($this->app->make(ExperimentRepository::class))->toBe($manager->repository());
});

it('defines an experiment again under the same name', function () {
    Bandit::define('hero', ['variants' => ['only'], 'goal' => 'signup']);

    expect($this->app->make(ExperimentRepository::class)->find('hero')->variants)->toBe(['only']);
});

it('builds a custom experiment driver once', function () {
    $built = 0;
    $this->reconfigure(['bandit.experiments.driver' => 'counted']);
    Bandit::extend('counted', function () use (&$built) {
        $built++;

        return new ConfigExperimentRepository(['plan' => ['variants' => ['x'], 'goal' => 'g']], []);
    });

    $this->app->make(ExperimentRepository::class)->all();
    $this->app->make(ExperimentRepository::class)->find('plan');
    Bandit::snapshots();

    expect($built)->toBe(1);
});
