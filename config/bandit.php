<?php

use Forcada\Bandit\Bots\CrawlerDetectDetector;
use Forcada\Bandit\Policies\EpsilonGreedy;
use Forcada\Bandit\Policies\LinUcb;
use Forcada\Bandit\Policies\ThompsonSampling;
use Forcada\Bandit\Policies\Ucb1;
use Forcada\Bandit\Selectors\LinearSelector;
use Forcada\Bandit\Selectors\WeightedSelector;

return [

    /*
    | Master switch. When false every experiment renders its control variant, and no
    | cookies are set and no events recorded.
    */
    'enabled' => env('BANDIT_ENABLED', true),

    /*
    | Database connection for the package tables. Null uses the default connection.
    */
    'connection' => env('BANDIT_DB_CONNECTION'),

    /*
    | Where experiments are defined.
    |
    | "config":   the definitions below, plus any registered with Bandit::define().
    | "database": the bandit_experiments table, editable without a deploy.
    |
    | Other drivers can be registered with Bandit::extend().
    */
    'experiments' => [
        'driver' => env('BANDIT_EXPERIMENTS_DRIVER', 'config'),

        'definitions' => [
            // 'home-hero' => [
            //     'variants' => ['original', 'short', 'video'],
            //     'control' => 'original',
            //     'goal' => 'signup',
            //     'enabled' => env('BANDIT_HOME_HERO', true),
            // ],
        ],
    ],

    /*
    | Values an experiment takes when its definition does not set them.
    */
    'defaults' => [
        // "binary" (it happened or not) or "numeric" (an amount, such as revenue).
        'reward' => 'binary',

        'policy' => 'thompson',
        'options' => [],

        // Seconds after an impression during which a reward still counts for it.
        'attribution_window' => 86400,

        'rules' => [
            // Impressions a variant needs before the rules below judge it.
            'min_impressions' => 100,
            // Stop serving a variant whose probability of being the best is below this, e.g. 0.01.
            'retire_below' => null,
            // Serve only one variant once its probability of being the best reaches this, e.g. 0.95.
            'winner_above' => null,
        ],

        'decay' => [
            // Seconds after which past results count half. Null never forgets.
            'half_life' => null,
            // Seconds of past results taken into account. Null takes all of them.
            'window' => null,
        ],
    ],

    /*
    | What is known about a visitor, for experiments that declare segments: a class
    | implementing Contracts\AttributeResolver. Bandit::resolveAttributesUsing() sets a
    | closure instead.
    */
    'attributes' => [
        'resolver' => null,
    ],

    /*
    | Policies by name. A class implements Contracts\Allocator or Contracts\Learner.
    */
    'policies' => [
        'thompson' => ThompsonSampling::class,
        'epsilon_greedy' => EpsilonGreedy::class,
        'ucb1' => Ucb1::class,
        'linucb' => LinUcb::class,
    ],

    /*
    | Selectors by snapshot type.
    */
    'selectors' => [
        'weights' => WeightedSelector::class,
        'linear' => LinearSelector::class,
    ],

    /*
    | How impressions and rewards are counted.
    |
    | "database": one atomic write per event.
    | "buffered": counted in a cache store and written to the database in batches. The
    |             store needs atomic increments.
    | "auto":     buffered when the buffer store counts in memory (redis, memcached,
    |             apc, octane), database otherwise.
    */
    'stats' => [
        'driver' => env('BANDIT_STATS_DRIVER', 'auto'),

        // Seconds of results kept per database row.
        'bucket' => 3600,

        'buffer' => [
            // Cache store holding the counters. Null uses the default store.
            'store' => env('BANDIT_BUFFER_STORE'),
            // Seconds of results per counter. A counter is written once its time has passed.
            'interval' => 10,
            // Who writes the counters to the database.
            // "request": each server, as its requests finish. For a store local to the server.
            // "command": bandit:flush or bandit:learn. For a store shared by the servers.
            // "auto":    request for apc, octane and array stores, command for the others.
            'flush' => env('BANDIT_BUFFER_FLUSH', 'auto'),
        ],
    ],

    /*
    | A record of every counted impression and reward with the segment it came from.
    |
    | null:       none.
    | "database": one row per event in the bandit_events table. It is for analysis and
    |             export; the policies do not read it. It costs an insert per event.
    */
    'events' => [
        'driver' => env('BANDIT_EVENTS_DRIVER'),
    ],

    /*
    | Cache store that remembers which visitors already counted an impression or a
    | reward. It must be shared by every node serving the application. Null uses the
    | default store.
    */
    'trials' => [
        'store' => env('BANDIT_TRIALS_STORE'),
    ],

    /*
    | Cache in front of the snapshots and the database experiment definitions. It may be
    | local to each node. The ttl is how long a node can take to notice a change, such
    | as an experiment being switched off; 0 disables the cache.
    */
    'cache' => [
        'store' => env('BANDIT_CACHE_STORE'),
        'ttl' => 30,
    ],

    'snapshots' => [
        // Seconds browsers and proxies may cache the public snapshots document.
        'max_age' => 30,

        // Filesystem disk bandit:learn also writes the document to, publicly readable,
        // so it can be served from a CDN. Null writes it nowhere.
        'disk' => env('BANDIT_SNAPSHOTS_DISK'),
        'path' => env('BANDIT_SNAPSHOTS_PATH', 'bandit/snapshots.json'),
    ],

    /*
    | bandit:learn recomputes the traffic shares and has to run regularly. By default the
    | package adds it to the application's scheduler, every minute and on one server.
    | Set this to false to run the command yourself, from a cron job or a worker container.
    */
    'learn' => [
        'schedule' => env('BANDIT_LEARN_SCHEDULE', true),
    ],

    /*
    | Who reports that a variant was seen.
    |
    | "server": the application, when it renders the variant.
    | "client": the browser. Use it when pages are served from a cache.
    */
    'impressions' => env('BANDIT_IMPRESSIONS', 'server'),

    /*
    | Bots get the control variant and are never counted.
    */
    'bots' => [
        'exclude' => true,
        'detector' => CrawlerDetectDetector::class,
    ],

    'cookie' => [
        // Variants the visitor holds. The same for everyone holding the same variants.
        'name' => 'bandit',
        // Random id of the visitor.
        'visitor' => 'bandit_vid',
        // Impressions already counted, so repeat views cost nothing.
        'trials' => 'bandit_seen',
        // Minutes.
        'lifetime' => 43200,
        'path' => '/',
        'domain' => null,
        'secure' => null,
        'same_site' => 'lax',
    ],

    'routes' => [
        'enabled' => true,
        'prefix' => 'bandit',
        // Applied to the events endpoint, which browsers post impressions and rewards to.
        // A rate limit per address, such as 'throttle:600,1', also drops the events of
        // visitors who share one: offices, mobile carriers, or everyone when the
        // application does not know its proxies.
        'middleware' => [],
    ],

];
