<?php

namespace Forcada\Bandit;

use Forcada\Bandit\Console\FlushCommand;
use Forcada\Bandit\Console\LearnCommand;
use Forcada\Bandit\Contracts\BotDetector;
use Forcada\Bandit\Contracts\EventLog;
use Forcada\Bandit\Contracts\ExperimentRepository;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Contracts\StatsStore;
use Forcada\Bandit\Events\DatabaseEventLog;
use Forcada\Bandit\Events\NullEventLog;
use Forcada\Bandit\Experiments\ConfigExperimentRepository;
use Forcada\Bandit\Experiments\DatabaseExperimentRepository;
use Forcada\Bandit\Experiments\ExperimentManager;
use Forcada\Bandit\Http\Middleware\GuardSharedCaches;
use Forcada\Bandit\Math\Sampler;
use Forcada\Bandit\Policies\PolicyRegistry;
use Forcada\Bandit\Selectors\SelectorRegistry;
use Forcada\Bandit\Snapshots\DatabaseSnapshotStore;
use Forcada\Bandit\Snapshots\SnapshotPublisher;
use Forcada\Bandit\Stats\BufferedStatsStore;
use Forcada\Bandit\Stats\DatabaseStatsStore;
use Forcada\Bandit\Stats\StatsConfig;
use Forcada\Bandit\Support\Memory;
use Forcada\Bandit\Support\RefreshingCache;
use Forcada\Bandit\Trials\TrialStore;
use Forcada\Bandit\View\Components\Experiment as ExperimentComponent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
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
    /**
     * Services that hold nothing about a visitor and can serve every request of a worker.
     */
    private const LONG_LIVED = [
        Bandit::class,
        ExperimentRepository::class,
        SnapshotStore::class,
        StatsStore::class,
        TrialStore::class,
        SelectorRegistry::class,
        BotDetector::class,
        EventLog::class,
        Sampler::class,
    ];

    public function register(): void
    {
        $this->mergeConfig();

        $this->app->singleton(Bandit::class, fn (Application $app) => new Bandit($app, $app['config']['bandit']));

        $this->app->singleton(Sampler::class, fn () => new Sampler(new Randomizer(new Xoshiro256StarStar)));

        $this->app->singleton(PolicyRegistry::class, fn (Application $app) => new PolicyRegistry($app, $app['config']['bandit.policies']));

        $this->app->singleton(SelectorRegistry::class, fn (Application $app) => new SelectorRegistry($app, $app['config']['bandit.selectors']));

        $this->app->singleton(EventLog::class, fn (Application $app) => match ($driver = $app['config']['bandit.events.driver']) {
            null => new NullEventLog,
            'database' => new DatabaseEventLog($app['db'], $app['config']['bandit.connection']),
            default => throw new InvalidArgumentException("Unknown events driver [{$driver}]."),
        });

        $this->app->singleton(Memory::class);

        $this->app->bind(RefreshingCache::class, fn (Application $app) => new RefreshingCache(
            $app['cache']->store($app['config']['bandit.cache.store']),
            $app->make(Memory::class),
            (int) $app['config']['bandit.cache.ttl'],
        ));

        $this->app->singleton(BotDetector::class, fn (Application $app) => $app->make($app['config']['bandit.bots.detector']));

        $this->app->singleton(TrialStore::class, fn (Application $app) => new TrialStore(
            $app['cache']->store($app['config']['bandit.trials.store']),
        ));

        $this->registerExperiments();
        $this->registerStores();
    }

    public function boot(): void
    {
        // Created with the application, so a long-lived worker keeps it across requests.
        $this->app->make(Memory::class);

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
        $this->bootOctane();

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/bandit.php' => $this->app->configPath('bandit.php')], 'bandit-config');
            $this->commands([LearnCommand::class, FlushCommand::class]);
            $this->bootSchedule();
        }
    }

    /**
     * Fill in whatever the application's config file leaves out, at any depth, so a file
     * published by an earlier version keeps working when new settings appear.
     */
    private function mergeConfig(): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make('config');

        $config->set('bandit', self::fillIn(require __DIR__.'/../config/bandit.php', $config->get('bandit', [])));
    }

    /**
     * The application's values over the defaults. Settings are merged key by key; lists
     * and empty arrays are taken whole, so a list can be shortened or emptied.
     *
     * @param  array<array-key, mixed>  $defaults
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function fillIn(array $defaults, array $values): array
    {
        foreach ($values as $key => $value) {
            $default = $defaults[$key] ?? null;

            $defaults[$key] = is_array($value) && is_array($default) && $default !== [] && ! array_is_list($default)
                ? self::fillIn($default, $value)
                : $value;
        }

        return $defaults;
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
            $app->make(RefreshingCache::class),
            $app->make(Memory::class),
            $app->make(ExceptionHandler::class),
            $app['config']['bandit.defaults'],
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
            $app->make(Memory::class),
            max((int) $app['config']['bandit.stats.buffer.interval'], 1),
        ));

        $this->app->singleton(StatsStore::class, fn (Application $app) => match ($driver = StatsConfig::driver($app['config'])) {
            'database' => $app->make(DatabaseStatsStore::class),
            'buffered' => $app->make(BufferedStatsStore::class),
            default => throw new InvalidArgumentException("Unknown stats driver [{$driver}]."),
        });

        $this->app->singleton(SnapshotPublisher::class, fn (Application $app) => new SnapshotPublisher(
            $app->make(Bandit::class),
            $app->make('filesystem'),
            $app['config']['bandit.snapshots.disk'],
            $app['config']['bandit.snapshots.path'],
        ));

        $this->app->singleton(SnapshotStore::class, fn (Application $app) => new DatabaseSnapshotStore(
            $app['db'],
            $app['config']['bandit.connection'],
            $app->make(RefreshingCache::class),
        ));
    }

    private function bootBlade(): void
    {
        Blade::component('bandit', ExperimentComponent::class);

        Blade::directive('variant', fn (string $expression) => '<?php if (\\'.Facades\Bandit::class."::shows({$expression})): echo \\".Facades\Bandit::class."::marker({$expression}); ?>");

        Blade::directive('endvariant', fn () => '<?php endif; ?>');
    }

    /**
     * With the buffered driver flushing on requests, each node moves what it counted to
     * the database as its requests finish. A long-lived worker tries once per interval.
     */
    private function bootBuffer(): void
    {
        $tried = 0;

        $this->app->terminating(function () use (&$tried) {
            $config = Container::getInstance()->make('config');

            if (StatsConfig::driver($config) !== 'buffered' || StatsConfig::flush($config) !== 'request') {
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

    /**
     * Octane handles each request in a copy of the application and discards what the
     * copy creates. Creating the package's services when a worker starts keeps them, and
     * what they hold in memory, for every request the worker serves.
     */
    private function bootOctane(): void
    {
        $this->app->make('events')->listen('Laravel\\Octane\\Events\\WorkerStarting', function (object $event) {
            try {
                foreach (self::LONG_LIVED as $service) {
                    $event->app->make($service);
                }
            } catch (Throwable $exception) {
                $event->app->make(ExceptionHandler::class)->report($exception);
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
