# Laravel Bandit

Multi-armed bandit experiments for Laravel. Define several variants of a view, and the
package serves them to visitors, measures which ones reach your goal, and keeps moving
traffic towards the best.

Unlike an A/B test, there is no fixed split and no end date: each variant's share of
traffic follows its results, and variants can be added or removed while the experiment runs.

## Requirements

- PHP 8.3 or later
- Laravel 12 or 13
- A database. Redis is optional.

## Installation

```bash
composer require forcada/laravel-bandit
php artisan migrate
php artisan vendor:publish --tag=bandit-config
```

`bandit:learn` has to run regularly; see [Running the learner](#running-the-learner).
Until its first run visitors are split evenly between the variants, and counted.

## Defining an experiment

In `config/bandit.php`:

```php
'experiments' => [
    'driver' => 'config',

    'definitions' => [
        'home-hero' => [
            'variants' => ['original', 'short', 'video'],
            'control' => 'original',
            'goal' => 'signup',
            'enabled' => env('BANDIT_HOME_HERO', true),
        ],
    ],
],
```

| Key | Meaning | Default |
|---|---|---|
| `variants` | Names of the variants. | required |
| `control` | The normal view, served whenever the experiment is not running. | first variant |
| `goal` | Name of the reward that counts for this experiment. | required |
| `reward` | `binary` (it happened or not) or `numeric` (an amount, such as revenue). | `binary` |
| `enabled` | Whether the experiment runs. | `true` |
| `policy` | `thompson`, `epsilon_greedy`, `ucb1` or `linucb`. | `thompson` |
| `options` | Policy options: `draws` (Thompson), `epsilon` (epsilon-greedy), `alpha` and `lambda` (LinUCB). | `[]` |
| `attribution_window` | Seconds after an impression during which a reward counts for it. | `86400` |
| `rules.min_impressions` | Impressions a variant needs before the rules judge it. Until then it gets at most an even share of the traffic. | `100` |
| `rules.retire_below` | Stop serving a variant whose probability of being the best is below this. | off |
| `rules.winner_above` | Serve one variant only once its probability of being the best reaches this. | off |
| `decay.half_life` | Seconds after which past results count half. | off |
| `decay.window` | Seconds of past results taken into account. | all |
| `segments` | Visitor attributes that split the results; see [Segments](#segments). | none |

Names start with a letter and contain letters, digits, `-` and `_`. The `defaults` section
of the config file sets these values for every experiment.

Experiments can also be registered in code, from a service provider:

```php
Bandit::define('pricing', ['variants' => ['monthly', 'yearly'], 'goal' => 'purchase', 'reward' => 'numeric']);
```

### Experiments in the database

With `BANDIT_EXPERIMENTS_DRIVER=database`, experiments are rows of `bandit_experiments`
and can be changed without a deploy:

```php
use Forcada\Bandit\Models\Experiment;

Experiment::create([
    'name' => 'home-hero',
    'definition' => ['variants' => ['original', 'short'], 'goal' => 'signup'],
]);
```

`definition` takes the same keys as a config entry. Changes reach each server within
`cache.ttl` seconds.

## Segments

An experiment can learn a different answer for different kinds of visitor. Declare the
attributes that tell them apart, each with the values it distinguishes:

```php
'home-hero' => [
    'variants' => ['original', 'short', 'video'],
    'goal' => 'signup',
    'segments' => [
        'device' => ['mobile', 'desktop'],
        'country' => ['es', 'fr', 'de'],
    ],
],
```

Then say how to read those attributes from a request, in a service provider:

```php
Bandit::resolveAttributesUsing(fn (Request $request) => [
    'device' => $request->header('Sec-CH-UA-Mobile') === '?1' ? 'mobile' : 'desktop',
    'country' => strtolower((string) $request->header('CF-IPCountry')),
]);
```

or name a class implementing `Contracts\AttributeResolver` under `attributes.resolver`
in the config file. The resolver also runs on the requests browsers send to report
events, so it should rely on what every request carries: headers, cookies, the user.

Every combination of values is a segment, such as `mobile|es`. A value that is missing,
not text or not declared counts as `other`, so the example above has 3 × 4 = 12 segments.
An experiment can declare up to 500.

Each segment keeps its own results, and gets its own weights and its own outcome of the
rules once one of its variants has `rules.min_impressions` impressions there. Until then,
and for visitors nothing is known about, the weights of everyone together are used. A
variant can be the winner for one segment and retired in another.

Names and values start with a letter and contain letters, digits, `-` and `_`; a value
cannot be `other`.

### A model instead of separate segments

With many segments, each one takes long to gather enough results of its own. The `linucb`
policy learns across them instead: for each variant it fits a model of the reward as a
function of the visitor's attributes, so what mobile visitors from Spain do also informs
what is expected of mobile visitors and of visitors from Spain.

```php
'home-hero' => [
    'variants' => ['original', 'short', 'video'],
    'goal' => 'signup',
    'policy' => 'linucb',
    'segments' => [
        'device' => ['mobile', 'desktop'],
        'country' => ['es', 'fr', 'de'],
    ],
],
```

Each visitor gets the variant whose model expects the most of them, counting what the
model does not know yet in its favour. `options.alpha` (1.0 by default) says how much
that uncertainty counts; `options.lambda` (1.0) is the ridge that keeps a model defined
before it has data.

- A variant with fewer than `rules.min_impressions` impressions has no model to trust:
  each such variant gets an even share of the visitors, and the rest go by the models.
- `retire_below` and `winner_above` do not apply, since no variant wins for everyone.
- The models are fitted from the results kept per segment, so the declaration is the
  same as for segments and no record of single visitors is needed.

## Rendering variants

Blade component, one slot per variant:

```blade
<x-bandit name="home-hero">
    <x-slot:original> ... </x-slot>
    <x-slot:short> ... </x-slot>
    <x-slot:video> ... </x-slot>
</x-bandit>
```

A variant without a slot renders the default slot. Blade evaluates every slot; to
evaluate only the chosen one, use the directive:

```blade
@variant('home-hero', 'original')
    ...
@endvariant
@variant('home-hero', 'short')
    ...
@endvariant
```

In PHP:

```php
$variant = Bandit::variant('home-hero');   // choose, without counting an impression
Bandit::impression('home-hero');           // count that the visitor saw it

if (Bandit::shows('home-hero', 'short')) { // both at once
    // ...
}
```

A visitor keeps the variant they were given, in a cookie, for as long as it is served.
An impression is counted once per visitor and attribution window.

### Cookies

| Cookie | Holds |
|---|---|
| `bandit` | The variants the visitor holds. The same value for everyone holding the same variants. |
| `bandit_vid` | A random id for the visitor, created when there is something to count. |
| `bandit_seen` | The impressions already counted and until when, so repeat views cost nothing. |

None is encrypted or `HttpOnly`: the JavaScript client and edge workers read them. Their
names, lifetime, domain and `SameSite` policy are set under `cookie` in the config file.

## Counting rewards

```php
Bandit::reward('signup');
Bandit::reward('purchase', $order->total);
```

Every experiment with that goal in which the visitor has seen a variant inside the
attribution window is rewarded, once.

## How traffic moves

`bandit:learn` turns the results so far into each variant's share of traffic:

- **`thompson`**: each variant's share is its probability of being the best. The default.
- **`epsilon_greedy`**: a fixed share (`epsilon`, 0.1 by default) is spread over all
  variants and the rest goes to the best so far.
- **`ucb1`**: all traffic goes to the variant with the highest upper confidence bound.
- **`linucb`**: each visitor gets the variant a model expects the most of for their
  attributes; see [A model instead of separate segments](#a-model-instead-of-separate-segments).

A variant with fewer than `rules.min_impressions` impressions gets at most an even share,
whatever the policy says. A policy is optimistic about a variant it knows nothing about,
and would otherwise send a new one most of the traffic before there is any evidence for it.

The other rules and the decay settings are optional. Without them traffic keeps following
the results. `retire_below` and `winner_above` are evaluated again on every run:

- A variant retired because a winner was declared comes back when the winner no longer
  qualifies, for example when a new variant joins the experiment.
- A variant retired by `retire_below` gets no traffic, so its results stay as they are
  and it stays retired. It only comes back when `decay` lets old results fade.

With `decay`, a variant that stops performing loses its share.

### Running the learner

`bandit:learn` recomputes the shares and stores them in the database, where every server
picks them up within `cache.ttl` seconds. Run it about once a minute, in one of two ways:

- **Laravel's scheduler**, the default: the package adds the command to the schedule,
  every minute and on one server. The application's scheduler has to be running.
- **Your own runner**: set `BANDIT_LEARN_SCHEDULE=false` and run the command from
  wherever the application's commands run, such as a cron job, a Kubernetes CronJob or a
  worker container. It needs the same database as the web servers and nothing else from
  them. Where the runner keeps one process alive, `bandit:learn --every=60` learns again
  every 60 seconds until it is stopped.

```bash
php artisan bandit:learn            # all experiments
php artisan bandit:learn home-hero  # one
```

## Switching experiments off

- `BANDIT_ENABLED=false` renders the control of every experiment, sets no cookies and
  records nothing.
- An experiment's `enabled` flag does the same for that experiment: an env variable with
  the config driver, a column with the database driver.

If the package cannot reach its storage, it reports the error and renders the control.

## Bots

Requests from crawlers, detected with
[jaybizzle/crawler-detect](https://github.com/JayBizzle/Crawler-Detect), get the control
and are never counted. In `config/bandit.php`:

```php
'bots' => [
    'exclude' => true,
    'detector' => CrawlerDetectDetector::class, // any Contracts\BotDetector
],
```

## Storage

Everything is kept in the database and in Laravel cache stores, each configurable:

| Setting | Holds | Requirement |
|---|---|---|
| `stats.driver` | Impressions and rewards. `database` writes each event; `buffered` counts in a cache store (`BANDIT_BUFFER_STORE`) and writes in batches. The default, `auto`, buffers when that store counts in memory (`redis`, `memcached`, `apc`, `octane`) and writes each event otherwise. | The buffer store needs atomic increments. |
| `trials.store` | Which visitors already counted an impression or reward. | Shared by every server. |
| `cache.store` | Snapshots and database experiment definitions, for `cache.ttl` seconds. | May be local to each server. |
| `events.driver` | Off by default. `database` keeps a row per counted impression and reward, with its segment, in `bandit_events`, for analysis or export. | One insert per counted event. Nothing identifying the visitor is stored. |

With several servers, `trials.store` must be a shared store such as `database`, `redis`
or `memcached`. Per-server stores such as `apc` or `octane` fit `cache.store`.

The stats buffer works with either kind. `BANDIT_BUFFER_FLUSH` says who writes the
counters to the database, and by default follows the store:

- `request`, for a per-server store: each server writes what it counted as its requests
  finish.
- `command`, for a shared store: `bandit:learn` writes the counters before it learns, and
  `bandit:flush` does so on its own. Counters wait up to an hour to be written.

The package keeps nothing about a visitor between requests, so it runs under PHP-FPM and
Laravel Octane alike. On an Octane worker its services are created once and keep the
snapshots in memory.

## High traffic

What a request costs depends on what there is to count:

| Request | Storage operations |
|---|---|
| Page view by a visitor whose impression is counted | One read of `cache.store` per experiment under PHP-FPM, none under Octane. |
| First page view of a visitor in an attribution window | The above, plus opening the trial in `trials.store` and counting the impression. |
| Reward | Reading and closing the trial in `trials.store`, and counting the reward. |
| `/bandit/snapshots` | Cacheable by browsers and proxies for `snapshots.max_age` seconds. |

The defaults follow the application's cache store. When that is Redis or Memcached,
events are buffered there, trials are kept there, and nothing is written to the database
per event. With the `database` or `file` cache store each event is a database write,
which suits small and medium traffic only.

Two settings are worth adding on a busy site:

```dotenv
BANDIT_CACHE_STORE=apc           # or octane: snapshots stay on the server
BANDIT_IMPRESSIONS=client        # when pages are served from a cache
```

The events endpoint has no rate limit of its own, because a limit per address drops the
events of visitors who share one. Limit it at the edge, or add a middleware under
`routes.middleware`.

When a snapshot's cache expires, one request reloads it while the others keep using the
previous one, and the previous one keeps being served if the database cannot be reached.

## JavaScript

```bash
npm install @forcada/laravel-bandit
```

```js
import { Bandit } from '@forcada/laravel-bandit';

const bandit = new Bandit();

const variant = await bandit.variant('home-hero'); // null for an unknown experiment
bandit.impression('home-hero');
bandit.reward('signup');
```

The client reads the snapshots the application publishes at `/bandit/snapshots`, chooses
exactly as the application would, keeps the same cookies, and reports to `/bandit/events`.

For experiments with segments, give the client the same attributes the application
resolves; `Bandit::attributes()` returns them for the current visitor:

```js
new Bandit({ attributes: { device: 'mobile', country: 'es' } });
```

When the application already chose, pass its assignments and nothing is fetched. With
Inertia:

```php
Inertia::share('bandit', fn () => Bandit::assignments(['home-hero']));
```

```js
new Bandit({ assignments: page.props.bandit });
```

### Vue

```js
import { createBandit } from '@forcada/laravel-bandit/vue';

app.use(createBandit({ assignments: page.props.bandit }));
```

```vue
<script setup>
import { Experiment, useVariant } from '@forcada/laravel-bandit/vue';

const variant = useVariant('home-hero'); // ref, null until known
</script>

<template>
    <Experiment name="home-hero">
        <template #original> ... </template>
        <template #short> ... </template>
        <template #default> ... </template>
    </Experiment>
</template>
```

`Experiment` renders the default slot until the variant is known, and reports the
impression once the variant is on screen.

## Cached pages

A page served from a cache never reaches the application, so set
`BANDIT_IMPRESSIONS=client`: the Blade component and directive then leave a marker in the
page, and the browser reports what it rendered. It reports once per visitor and
attribution window: the application answers with the `bandit_seen` cookie, and the client
stays quiet while that cookie covers the variant.

```js
new Bandit().track();
```

There are four ways to combine the experiments with a cache.

### Vary the cache by assignment

The `bandit` cookie reads the same for every visitor holding the same variants, so it can
be part of the cache key. With nginx:

```nginx
proxy_cache_key "$scheme$request_method$host$request_uri$cookie_bandit";
```

Add the `bandit.cache` middleware to the cached routes. It marks a response
`private, no-store` when it is specific to one visitor: it sets one of their cookies, or
a bot was served. `Bandit::cacheKey()` returns the same string for caches inside
the application.

### Choose in the browser

Cache one page for everybody and let the client choose and render, as in the JavaScript
section. Nothing has to vary in the cache.

The client reads the snapshots from the application at `/bandit/snapshots`. To keep even
that request away from the application, set `BANDIT_SNAPSHOTS_DISK` to a filesystem disk:
`bandit:learn` then also writes the document there, publicly readable, at
`BANDIT_SNAPSHOTS_PATH` (`bandit/snapshots.json` by default). Point the client at it:

```js
new Bandit({ snapshotsUrl: 'https://cdn.example.com/bandit/snapshots.json' });
```

The published copy is rewritten on every learning run, so switching an experiment off
reaches it with the next run.

### Choose at the edge

A worker in front of the cache can choose for new visitors, so every request reaches the
cache already carrying the cookie. `assign` does the choosing:

```js
import { assign, getCookie, setCookie } from '@forcada/laravel-bandit';

const SNAPSHOTS = 'https://example.com/bandit/snapshots';

export default {
    async fetch(request) {
        const snapshots = await fetch(SNAPSHOTS)
            .then((response) => response.json())
            .then((body) => body.experiments)
            .catch(() => ({}));

        const cookies = request.headers.get('Cookie');
        const { value, changed } = assign(getCookie(cookies, 'bandit'), snapshots);

        if (!changed) {
            return fetch(request);
        }

        const headers = new Headers(request.headers);
        headers.set('Cookie', setCookie(cookies, 'bandit', value));

        const response = await fetch(new Request(request, { headers }));
        const copy = new Response(response.body, response);
        copy.headers.append('Set-Cookie', `bandit=${value}; Max-Age=2592000; Path=/; SameSite=Lax; Secure`);

        return copy;
    },
};
```

The cache behind the worker still has to vary by the `bandit` cookie.

### Cache the page, not the experiment

Give the experiment block a route of its own and include it from the cached page, with
an ESI include or a request from the browser. The page is cached once and only the block
varies by assignment.

## Extending

- **Policies**: add a class to `policies` in the config file. It implements
  `Contracts\Allocator` (a share of traffic per variant) or `Contracts\Learner` (a whole
  snapshot). A learner that produces its own type of snapshot also needs a
  `Contracts\Selector` under `selectors`, and browsers need the same selector in
  JavaScript to choose from it.
- **Experiment drivers**: `Bandit::extend('name', fn ($app) => $repository)` registers a
  `Contracts\ExperimentRepository`.
- **Bot detection**: set `bots.detector` to a `Contracts\BotDetector`.

## Testing

```bash
composer test          # PHP tests
composer coverage      # PHP tests, failing under 100% line coverage (needs pcov or Xdebug)
composer mutate        # mutation testing in one process, failing under an 85% score (needs pcov or Xdebug; slow)
composer lint          # code style
composer analyse       # static analysis
cd js && npm test      # JavaScript tests
cd js && npm run coverage  # JavaScript tests, failing under 100% coverage
```
