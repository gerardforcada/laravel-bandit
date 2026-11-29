<?php

use Forcada\Bandit\Experiments\ConfigExperimentRepository;
use Forcada\Bandit\Stats\ArrayStatsStore;
use Forcada\Bandit\Stats\BufferedStatsStore;
use Forcada\Bandit\Support\Memory;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Mockery\MockInterface;

/**
 * A buffered store over a real in-memory cache that also records every call made to it.
 *
 * @return array{BufferedStatsStore, MockInterface, ArrayStatsStore}
 */
function buffered(?Repository $cache = null, ?Memory $memory = null, int $interval = 10): array
{
    $cache = Mockery::spy($cache ?? new Repository(new ArrayStore));
    $sink = new ArrayStatsStore(3600);
    $experiments = new ConfigExperimentRepository(['hero' => ['variants' => ['a', 'b'], 'goal' => 'signup']], []);

    return [new BufferedStatsStore($sink, $cache, $experiments, $memory ?? new Memory, $interval), $cache, $sink];
}

beforeEach(function () {
    $this->travelTo('2026-11-27 10:00:03');
    $this->slot = intdiv(strtotime('2026-11-27 10:00:03 UTC'), 10);
    $this->key = fn (string $metric, string $variant = 'a', int $slot = 0) => 'bandit:buffer:'.($this->slot + $slot).":hero:*:{$variant}:{$metric}";
});

it('touches only the counters that have something to add', function () {
    [$store, $cache] = buffered();

    $store->record('hero', '*', 'a', impressions: 1);

    $cache->shouldHaveReceived('increment')->once()->with(($this->key)('impressions'), 1);
    $cache->shouldHaveReceived('add')->once()->with(($this->key)('impressions'), 0, 3600);
});

it('counts amounts as whole millionths', function () {
    [$store, $cache] = buffered();

    $store->record('hero', '*', 'a', rewards: 1, rewardSum: 12.3456789, rewardSquares: 152.4157875);

    $cache->shouldHaveReceived('increment')->with(($this->key)('rewards'), 1)->once();
    $cache->shouldHaveReceived('increment')->with(($this->key)('reward_sum'), Mockery::on(fn ($amount) => $amount === 12345679))->once();
    $cache->shouldHaveReceived('increment')->with(($this->key)('reward_squares'), Mockery::on(fn ($amount) => $amount === 152415788))->once();
    $cache->shouldNotHaveReceived('increment', [($this->key)('impressions'), Mockery::any()]);
});

it('rounds amounts to the nearest millionth', function (float $sum, int $expected) {
    [$store, $cache] = buffered();

    $store->record('hero', '*', 'a', rewardSum: $sum);

    $cache->shouldHaveReceived('increment')->with(($this->key)('reward_sum'), Mockery::on(fn ($amount) => $amount === $expected))->once();
})->with([[0.0000014, 1], [0.0000016, 2], [2.5, 2500000]]);

it('rounds the squares the same way', function (float $squares, int $expected) {
    [$store, $cache] = buffered();

    $store->record('hero', '*', 'a', rewardSquares: $squares);

    $cache->shouldHaveReceived('increment')->with(($this->key)('reward_squares'), Mockery::on(fn ($amount) => $amount === $expected))->once();
})->with([[0.0000014, 1], [0.0000016, 2], [6.25, 6250000]]);

it('asks the cache for one value and writes nothing when there is nothing new to flush', function () {
    [$store, $cache] = buffered();

    $store->record('hero', '*', 'a', impressions: 1);
    $this->travelTo('2026-11-27 10:00:13');
    $store->flush();

    $idle = Mockery::spy(new Repository($cache->getStore()));
    $again = new BufferedStatsStore(
        new ArrayStatsStore(3600),
        $idle,
        new ConfigExperimentRepository(['hero' => ['variants' => ['a', 'b'], 'goal' => 'signup']], []),
        new Memory,
        10,
    );

    $again->flush();

    $idle->shouldHaveReceived('get')->once()->with('bandit:buffer:cursor', 0);
    $idle->shouldNotHaveReceived('add');
    $idle->shouldNotHaveReceived('put');
    $idle->shouldNotHaveReceived('many');
});

it('files an event under the time it happened', function () {
    [$store, $cache] = buffered();

    $store->record('hero', '*', 'a', impressions: 1, at: strtotime('2026-11-27 09:58:20 UTC'));

    $cache->shouldHaveReceived('increment')->once()->with('bandit:buffer:'.intdiv(strtotime('2026-11-27 09:58:20 UTC'), 10).':hero:*:a:impressions', 1);
});

it('creates each counter once per slot and process', function () {
    $memory = new Memory;
    [$store, $cache] = buffered(memory: $memory);

    $store->record('hero', '*', 'a', impressions: 1);
    $store->record('hero', '*', 'a', impressions: 1);
    $store->record('hero', '*', 'b', impressions: 1);

    $cache->shouldHaveReceived('add')->twice();
    $cache->shouldHaveReceived('increment')->times(3);

    // The next slot has counters of its own.
    $this->travelTo('2026-11-27 10:00:13');
    $store->record('hero', '*', 'a', impressions: 1);
    $store->record('hero', '*', 'a', impressions: 1);

    $cache->shouldHaveReceived('add')->times(3);

    // Coming back to an earlier slot, the counter is made sure of again.
    $store->record('hero', '*', 'a', impressions: 1, at: strtotime('2026-11-27 10:00:03 UTC'));

    $cache->shouldHaveReceived('add')->times(4);
});

it('makes sure of a counter again from another process', function () {
    $shared = new Repository(new ArrayStore);
    [$first, $firstCache] = buffered($shared);
    [$second, $secondCache] = buffered($shared);

    $first->record('hero', '*', 'a', impressions: 2);
    $second->record('hero', '*', 'a', impressions: 3);

    $secondCache->shouldHaveReceived('add')->once();
    expect($shared->get(($this->key)('impressions')))->toBe(5);
});

it('writes closed slots once, with every amount, and clears them', function () {
    [$store, $cache, $sink] = buffered();

    $store->record('hero', '*', 'a', impressions: 4, rewards: 2, rewardSum: 3.5, rewardSquares: 6.25);
    $store->record('hero', '*', 'b', impressions: 1);
    $store->flush();

    expect($sink->buckets('hero'))->toBe([]);

    $this->travelTo('2026-11-27 10:00:13');
    $store->flush();
    $store->flush();

    $buckets = collect($sink->buckets('hero'))->keyBy('variant');

    expect($buckets)->toHaveCount(2)
        ->and($buckets['a']->start)->toBe(strtotime('2026-11-27 10:00:00 UTC'))
        ->and($buckets['a']->segment)->toBe('*')
        ->and([$buckets['a']->stats->impressions, $buckets['a']->stats->rewards, $buckets['a']->stats->rewardSum, $buckets['a']->stats->rewardSquares])->toBe([4.0, 2.0, 3.5, 6.25])
        ->and($buckets['b']->stats->impressions)->toBe(1.0)
        ->and($cache->get(($this->key)('impressions')))->toBeNull()
        ->and($cache->get(($this->key)('reward_squares')))->toBeNull()
        ->and($store->buckets('hero'))->toEqual($sink->buckets('hero'));
});

it('does not look again at slots it has already written', function () {
    $lookups = 0;
    $counting = new Repository(new class($lookups) extends ArrayStore
    {
        public function __construct(private int &$lookups)
        {
            parent::__construct();
        }

        public function many(array $keys)
        {
            $this->lookups++;

            return parent::many($keys);
        }
    });
    [$store] = buffered($counting);

    $store->record('hero', '*', 'a', impressions: 1);
    $this->travelTo('2026-11-27 10:00:13');
    $store->flush();
    $afterFirst = $lookups;

    $store->flush();

    expect($afterFirst)->toBeGreaterThan(0)->and($lookups)->toBe($afterFirst);

    // One slot later there is exactly one new slot to look at, in a single lookup.
    $this->travelTo('2026-11-27 10:00:23');
    $store->flush();

    expect($lookups)->toBe($afterFirst + 1);
});

it('looks back no further than counters are kept', function () {
    $lookups = 0;
    $counting = new Repository(new class($lookups) extends ArrayStore
    {
        public function __construct(private int &$lookups)
        {
            parent::__construct();
        }

        public function many(array $keys)
        {
            $this->lookups++;

            return parent::many($keys);
        }
    });
    [$store] = buffered($counting, interval: 600);

    // Counters live 18,000 seconds, thirty slots of 600: a first flush looks at those.
    $store->flush();

    expect($lookups)->toBe(30);
});

it('leaves a slot to whoever claimed it first', function () {
    $shared = new Repository(new ArrayStore);
    [$first, , $firstSink] = buffered($shared);
    [$second, , $secondSink] = buffered($shared);

    $first->record('hero', '*', 'a', impressions: 5);
    $this->travelTo('2026-11-27 10:00:13');
    $shared->add('bandit:buffer:flushing:'.$this->slot, 1, 60);
    $second->flush();

    expect($secondSink->buckets('hero'))->toBe([])
        ->and($shared->get(($this->key)('impressions')))->toBe(5);
});

it('reads counters a store hands back as text', function () {
    $store = new Repository(new class extends ArrayStore
    {
        public function many(array $keys)
        {
            return array_map(fn ($value) => $value === null ? null : (string) $value, parent::many($keys));
        }
    });
    [$buffer, , $sink] = buffered($store);

    $buffer->record('hero', '*', 'a', impressions: 3, rewardSum: 1.5);
    $this->travelTo('2026-11-27 10:00:13');
    $buffer->flush();

    expect($sink->buckets('hero')[0]->stats->impressions)->toBe(3.0)
        ->and($sink->buckets('hero')[0]->stats->rewardSum)->toBe(1.5);
});

it('keeps counters for an hour, or thirty intervals when that is longer', function (int $interval, int $ttl) {
    [$store, $cache] = buffered(interval: $interval);

    $store->record('hero', '*', 'a', impressions: 1);

    $cache->shouldHaveReceived('add')->once()->with(Mockery::any(), 0, $ttl);
})->with([[10, 3600], [120, 3600], [121, 3630], [600, 18000]]);

it('looks for nothing when there are no experiments', function () {
    $cache = Mockery::spy(new Repository(new ArrayStore));
    $store = new BufferedStatsStore(new ArrayStatsStore(3600), $cache, new ConfigExperimentRepository([], []), new Memory, 10);

    $this->travelTo('2026-11-27 10:00:13');
    $store->flush();

    $cache->shouldNotHaveReceived('many');
});

it('flushes every segment an experiment declares', function () {
    $cache = new Repository(new ArrayStore);
    $sink = new ArrayStatsStore(3600);
    $experiments = new ConfigExperimentRepository(['hero' => ['variants' => ['a', 'b'], 'goal' => 'signup', 'segments' => ['device' => ['mobile']]]], []);
    $store = new BufferedStatsStore($sink, $cache, $experiments, new Memory, 10);

    $store->record('hero', 'mobile', 'a', impressions: 2);
    $store->record('hero', 'other', 'b', impressions: 3, rewards: 1);
    // Recorded under a segment the experiment does not declare: nobody looks for it.
    $store->record('hero', 'tablet', 'a', impressions: 9);
    $this->travelTo('2026-11-27 10:00:13');
    $store->flush();

    $buckets = collect($sink->buckets('hero'))->mapWithKeys(fn ($bucket) => ["{$bucket->segment}/{$bucket->variant}" => [$bucket->stats->impressions, $bucket->stats->rewards]]);

    expect($buckets->all())->toBe(['mobile/a' => [2.0, 0.0], 'other/b' => [3.0, 1.0]]);
});

it('writes nothing it did not count for a slot', function () {
    [$store, , $sink] = buffered();

    $store->record('hero', '*', 'a', impressions: 4);
    $store->record('hero', '*', 'b', rewards: 2, rewardSum: 2.0, rewardSquares: 2.0);
    $this->travelTo('2026-11-27 10:00:13');
    $store->flush();

    $buckets = collect($sink->buckets('hero'))->keyBy('variant');
    $values = fn (string $variant) => [$buckets[$variant]->stats->impressions, $buckets[$variant]->stats->rewards, $buckets[$variant]->stats->rewardSum, $buckets[$variant]->stats->rewardSquares];

    expect($values('a'))->toBe([4.0, 0.0, 0.0, 0.0])
        ->and($values('b'))->toBe([0.0, 2.0, 2.0, 2.0]);
});
