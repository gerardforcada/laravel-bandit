<?php

namespace Forcada\Bandit\Tests;

use Forcada\Bandit\BanditServiceProvider;
use Forcada\Bandit\Contracts\SnapshotStore;
use Forcada\Bandit\Facades\Bandit;
use Forcada\Bandit\Http\AssignmentCookie;
use Forcada\Bandit\Http\TrialCookie;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\Stats\DatabaseStatsStore;
use Forcada\Bandit\Trainer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    public const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    public const VISITOR = '7b0e6a52-0b0e-4c59-9f1c-2f6f6f0c1a11';

    protected function getPackageProviders($app): array
    {
        return [BanditServiceProvider::class];
    }

    /**
     * Where this process compiles views. Empty when the process starts, so every Blade
     * test compiles its views again and depends on the registrations of the run itself,
     * not on what an earlier run left compiled.
     */
    private static ?string $compiledViews = null;

    protected function defineEnvironment($app): void
    {
        if (self::$compiledViews === null) {
            self::$compiledViews = sys_get_temp_dir().'/bandit-views-'.getmypid().'-'.bin2hex(random_bytes(4));
            mkdir(self::$compiledViews);

            register_shutdown_function(function (string $directory) {
                array_map('unlink', glob($directory.'/*') ?: []);
                rmdir($directory);
            }, self::$compiledViews);
        }

        $app['config']->set('view.compiled', self::$compiledViews);
        $app['config']->set('bandit.cache.ttl', 0);
        $app['config']->set('bandit.routes.middleware', []);
        $app['config']->set('bandit.experiments.definitions', [
            'hero' => ['variants' => ['a', 'b', 'c'], 'control' => 'a', 'goal' => 'signup'],
        ]);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('web')->group(function ($router) {
            $router->get('/variant', fn () => Bandit::variant('hero'));

            $router->get('/component', fn () => Blade::render(<<<'BLADE'
                <x-bandit name="hero"><x-slot:a>AAA</x-slot><x-slot:b>BBB</x-slot><x-slot:c>CCC</x-slot></x-bandit>
                BLADE));

            $router->get('/directive', fn () => Blade::render(<<<'BLADE'
                @variant('hero', 'a')AAA @endvariant @variant('hero', 'b')BBB @endvariant @variant('hero', 'c')CCC @endvariant
                BLADE));

            $router->get('/signup', function () {
                Bandit::reward('signup');

                return 'ok';
            });

            $router->get('/cached', fn () => Bandit::variant('hero'))->middleware('bandit.cache');
        });
    }

    /**
     * Store a snapshot giving the hero experiment's variants these weights.
     *
     * @param  array<string, float>  $weights
     * @param  array<string, string>  $statuses
     */
    protected function weights(array $weights, array $statuses = [], string $experiment = 'hero', string $control = 'a'): void
    {
        $entries = [];

        foreach ($weights as $variant => $weight) {
            $entries[$variant] = ['weight' => $weight, 'status' => $statuses[$variant] ?? 'active'];
        }

        $this->app->make(SnapshotStore::class)->put(
            new Snapshot($experiment, Snapshot::WEIGHTS, 1, $control, [Snapshot::ALL => $entries]),
        );
    }

    protected function learn(): void
    {
        $this->app->make(Trainer::class)->run();
    }

    /**
     * A request from a browser that already holds these cookies.
     *
     * @param  array<string, string>  $assignments
     * @param  array<string, array{variant: string, until: int}>  $seen
     */
    protected function visit(string $uri, array $assignments = [], ?string $visitor = self::VISITOR, string $agent = self::BROWSER, array $seen = []): TestResponse
    {
        $cookies = array_filter([
            'bandit' => AssignmentCookie::encode($assignments),
            'bandit_vid' => $visitor,
            'bandit_seen' => TrialCookie::encode($seen),
        ]);

        $this->app['cookie']->flushQueuedCookies();
        $this->unencryptedCookies = [];

        return $this->withUnencryptedCookies($cookies)->withHeader('User-Agent', $agent)->get($uri);
    }

    /**
     * A beacon from a browser that already holds these cookies.
     *
     * @param  list<array<string, mixed>>  $events
     * @param  array<string, array{variant: string, until: int}>  $seen
     */
    protected function beacon(array $events, ?string $visitor = self::VISITOR, string $agent = self::BROWSER, array $seen = []): TestResponse
    {
        $this->app['cookie']->flushQueuedCookies();

        return $this->call(
            'POST',
            '/bandit/events',
            cookies: array_filter(['bandit_vid' => $visitor, 'bandit_seen' => TrialCookie::encode($seen)]),
            server: ['HTTP_USER_AGENT' => $agent, 'CONTENT_TYPE' => 'text/plain'],
            content: json_encode(['events' => $events]),
        );
    }

    /**
     * Change the configuration after boot, rebuilding the services that read it.
     *
     * @param  array<string, mixed>  $config
     */
    protected function reconfigure(array $config): void
    {
        config($config);

        foreach (array_keys($this->app->getBindings()) as $abstract) {
            if (str_starts_with($abstract, 'Forcada\\Bandit\\')) {
                $this->app->forgetInstance($abstract);
            }
        }

        Bandit::clearResolvedInstances();
    }

    protected function cookie(TestResponse $response, string $name = 'bandit'): ?string
    {
        return $response->getCookie($name, false)?->getValue();
    }

    /**
     * Total results recorded for a variant.
     *
     * @return array{impressions: int, rewards: int, reward_sum: float}
     */
    protected function stats(string $variant, string $experiment = 'hero'): array
    {
        $row = DB::table(DatabaseStatsStore::TABLE)
            ->where('experiment', $experiment)
            ->where('variant', $variant)
            ->selectRaw('coalesce(sum(impressions), 0) as impressions, coalesce(sum(rewards), 0) as rewards, coalesce(sum(reward_sum), 0) as reward_sum')
            ->first();

        return ['impressions' => (int) $row->impressions, 'rewards' => (int) $row->rewards, 'reward_sum' => (float) $row->reward_sum];
    }
}
