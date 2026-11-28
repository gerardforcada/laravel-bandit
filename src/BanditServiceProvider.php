<?php

namespace Forcada\Bandit;

use Forcada\Bandit\Console\FlushCommand;
use Forcada\Bandit\Console\LearnCommand;
use Forcada\Bandit\Contracts\BotDetector;
use Forcada\Bandit\Contracts\EventLog;
use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Events\NullEventLog;
use Forcada\Bandit\Experiments\ConfigExperimentRepository;
use Forcada\Bandit\Experiments\DatabaseExperimentRepository;
use Forcada\Bandit\Experiments\ExperimentManager;
use Forcada\Bandit\Http\Middleware\GuardSharedCaches;
use Forcada\Bandit\Math\Sampler;
use Forcada\Bandit\Policies\PolicyRegistry;
use Forcada\Bandit\Selectors\SelectorRegistry;
use Forcada\Bandit\Snapshots\DatabaseSnapshotStore;
use Forcada\Bandit\Stats\BufferedStatsStore;
use Forcada\Bandit\Stats\DatabaseStatsStore;
use Forcada\Bandit\Trials\TrialStore;
use Forcada\Bandit\View\Components\Experiment as ExperimentComponent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Throwable;

final class BanditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bandit.php', 'bandit');

        $this->app->singleton(Bandit::class, fn (Application $app) => new Bandit($app, $app['config']['bandit']));

        $this->app->singleton(Sampler::class, fn () => new Sampler(new Randomizer(new Xoshiro256StarStar)));

        $this->app->singleton(PolicyRegistry::class, fn (Application $app) => new PolicyRegistry($app, $app['config']['bandit.policies']));

        $this->app->singleton(SelectorRegistry::class, fn (Application $app) => new SelectorRegistry($app, $app['config']['bandit.selectors']));

        $this->app->singleton(EventLog::class, NullEventLog::class);

        $this->app->singleton(BotDetector::class, fn (Application $app) => $app->make($app['config']['bandit.bots.detector']));

        $this->app->singleton(TrialStore::class, fn (Application $app) => new TrialStore(
            $app['cache']->store($app['config']['bandit.trials.store']),
        ));

        $this->registerExperiments();
        $this->registerStores();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'bandit');

        if ($this->app['config']['bandit.routes.enabled']) {
            $this->loadRoutesFrom(__DIR__.'/../routes/bandit.php');
        }

        $cookie = $this->app['config']['bandit.cookie'];
        EncryptCookies::except([$cookie['name'], $cookie['visitor'], $cookie['trials']]);

        $this->app->make(Router::class)->aliasMiddleware('bandit.cache', GuardSharedCaches::class);

        $this->bootBlade();
        $this->bootBuffer();

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/bandit.php' => $this->app->configPath('bandit.php')], 'bandit-config');
            $this->commands([LearnCommand::class, FlushCommand::class]);
            $this->bootSchedule();
        }
    }

    private function registerExperiments(): void
    {
        $this->app->singleton(ExperimentManager::class, fn (Application $app) => new ExperimentManager(
            $app,
            $app['config']['bandit.experiments.driver'],
        ));

        $this->app->singleton(ConfigExperimentRepository::class, fn (Application $app) => new ConfigExperimentRepository(
            $app['config']['bandit.experiments.definitions'],
            $app['config']['bandit.defaults'],
        ));

        $this->app->singleton(DatabaseExperimentRepository::class, fn (Application $app) => new DatabaseExperimentRepository(
            $app['cache']->store($app['config']['bandit.cache.store']),
            $app->make(ExceptionHandler::class),
            $app['config']['bandit.defaults'],
            (int) $app['config']['bandit.cache.ttl'],
        ));

        $this->app->bind(ExperimentRepository::class, fn (Application $app) => $app->make(ExperimentManager::class)->repository());
    }

    private function registerStores(): void
    {
        $this->app->singleton(DatabaseStatsStore::class, fn (Application $app) => new DatabaseStatsStore(
            $app['db'],
            $app['config']['bandit.connection'],
            max((int) $app['config']['bandit.stats.bucket'], 1),
        ));

        $this->app->singleton(BufferedStatsStore::class, fn (Application $app) => new BufferedStatsStore(
            $app->make(DatabaseStatsStore::class),
            $app['cache']->store($app['config']['bandit.stats.buffer.store']),
            $app->make(ExperimentRepository::class),
            max((int) $app['config']['bandit.stats.buffer.interval'], 1),
        ));

        $this->app->singleton(StatsStore::class, fn (Application $app) => match ($app['config']['bandit.stats.driver']) {
            'database' => $app->make(DatabaseStatsStore::class),
            'buffered' => $app->make(BufferedStatsStore::class),
            default => throw new InvalidArgumentException("Unknown stats driver [{$app['config']['bandit.stats.driver']}]."),
        });

        $this->app->singleton(SnapshotStore::class, fn (Application $app) => new DatabaseSnapshotStore(
            $app['db'],
            $app['config']['bandit.connection'],
            $app['cache']->store($app['config']['bandit.cache.store']),
            (int) $app['config']['bandit.cache.ttl'],
        ));
    }

    private function bootBlade(): void
    {
        Blade::component('bandit', ExperimentComponent::class);

        Blade::directive('variant', fn (string $expression) => '<?php if (\\'.Facades\Bandit::class."::shows({$expression})): echo \\".Facades\Bandit::class."::marker({$expression}); ?>");

        Blade::directive('endvariant', fn () => '<?php endif; ?>');
    }

    /**
     * With the buffered driver, each node moves what it counted to the database as its
     * requests finish. A long-lived worker tries once per flush interval.
     */
    private function bootBuffer(): void
    {
        $tried = 0;

        $this->app->terminating(function () use (&$tried) {
            $config = Container::getInstance()->make('config');

            if ($config->get('bandit.stats.driver') !== 'buffered') {
                return;
            }

            $slot = intdiv(Clock::now(), max((int) $config->get('bandit.stats.buffer.interval'), 1));

            if ($slot === $tried) {
                return;
            }

            $tried = $slot;

            try {
                Container::getInstance()->make(BufferedStatsStore::class)->flush();
            } catch (Throwable $exception) {
                Container::getInstance()->make(ExceptionHandler::class)->report($exception);
            }
        });
    }

    private function bootSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if ($this->app['config']['bandit.learn.schedule']) {
                $schedule->command('bandit:learn')->everyMinute()->onOneServer()->withoutOverlapping();
            }
        });
    }
}
