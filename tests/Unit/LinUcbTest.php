<?php

use Forcada\Bandit\ArmStats;
use Forcada\Bandit\Context;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Policies\LinUcb;
use Forcada\Bandit\Selectors\LinearSelector;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\Stats\ArrayStatsStore;
use Forcada\Bandit\Stats\StatsAggregator;

use function Forcada\Bandit\Tests\Unit\binary;
use function Forcada\Bandit\Tests\Unit\experiment;
use function Forcada\Bandit\Tests\Unit\numeric;
use function Forcada\Bandit\Tests\Unit\sampler;

function byDevice(array $definition = []): Experiment
{
    return experiment($definition + ['policy' => 'linucb', 'segments' => ['device' => ['mobile', 'desktop']]]);
}

it('turns attributes into a constant and a flag per declared value', function (array $attributes, array $features) {
    $experiment = experiment(['segments' => ['device' => ['mobile', 'desktop'], 'country' => ['es']]]);

    expect($experiment->features($attributes))->toBe($features);
})->with([
    'both declared' => [['device' => 'desktop', 'country' => 'es'], [1.0, 0.0, 1.0, 1.0]],
    'one declared' => [['device' => 'mobile', 'country' => 'fr'], [1.0, 1.0, 0.0, 0.0]],
    'nothing known' => [[], [1.0, 0.0, 0.0, 0.0]],
    'other values' => [['device' => 'other', 'country' => 5], [1.0, 0.0, 0.0, 0.0]],
]);

it('has a constant as its only feature without segments', function () {
    expect(experiment()->features(['device' => 'mobile']))->toBe([1.0])
        ->and(experiment()->featuresOf('*'))->toBe([1.0])
        ->and(experiment()->featuresOf('mobile'))->toBeNull();
});

it('reads the features of a segment', function () {
    expect(byDevice()->featuresOf('mobile'))->toBe([1.0, 1.0, 0.0])
        ->and(byDevice()->featuresOf('other'))->toBe([1.0, 0.0, 0.0])
        ->and(byDevice()->featuresOf('tablet'))->toBeNull()
        ->and(byDevice()->featuresOf('*'))->toBeNull();
});

it('fits a ridge regression per variant from the results of each segment', function () {
    $snapshot = (new LinUcb)->learn(byDevice(), [
        'mobile' => ['a' => binary(100, 30)],
        'desktop' => ['a' => binary(200, 20)],
        'other' => ['a' => binary(50, 5)],
    ], 42);

    $model = $snapshot->payload['variants']['a'];

    // Expected values from an independent implementation: mobile converts about 30%,
    // desktop and the rest about 10%.
    expect($snapshot->type)->toBe(Snapshot::LINEAR)
        ->and($snapshot->version)->toBe(42)
        ->and($snapshot->control)->toBe('a')
        ->and($snapshot->experiment)->toBe('hero')
        ->and($snapshot->payload['alpha'])->toBe(1.0)
        ->and(array_keys($snapshot->payload['variants']))->toBe(['a', 'b', 'c'])
        ->and($model['theta'])->toBe([0.10184995, 0.19618817, -0.00184075])
        ->and($model['inverse'])->toBe([
            [0.01887322, -0.01868636, -0.01877933],
            [-0.01868636, 0.02840233, 0.01859339],
            [-0.01877933, 0.01859339, 0.02366102],
        ])
        ->and($model['proven'])->toBeTrue();
});

it('starts a variant without results from the ridge alone', function () {
    $model = (new LinUcb)->learn(byDevice(), [], 1)->payload['variants']['b'];

    expect($model)->toBe([
        'theta' => [0.0, 0.0, 0.0],
        'inverse' => [[1.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]],
        'proven' => false,
    ]);
});

it('takes the ridge and the exploration weight from the options', function () {
    $snapshot = (new LinUcb)->learn(byDevice(['options' => ['lambda' => 4, 'alpha' => '0.25']]), [], 1);

    expect($snapshot->payload['alpha'])->toBe(0.25)
        ->and($snapshot->payload['variants']['a']['inverse'][0][0])->toBe(0.25);
});

it('keeps the ridge positive and the exploration weight from going negative', function () {
    $snapshot = (new LinUcb)->learn(byDevice(['options' => ['lambda' => 0, 'alpha' => -3]]), [], 1);

    expect($snapshot->payload['alpha'])->toBe(0.0)
        ->and($snapshot->payload['variants']['a']['inverse'][0][0])->toEqualWithDelta(1e6, 1.0);
});

it('counts a variant as proven from its minimum impressions over all segments', function () {
    $learn = fn (int $mobile, int $desktop) => (new LinUcb)->learn(byDevice(['rules' => ['min_impressions' => 100]]), [
        'mobile' => ['a' => binary($mobile, 1)],
        'desktop' => ['a' => binary($desktop, 1)],
    ], 1)->payload['variants'];

    expect($learn(60, 39)['a']['proven'])->toBeFalse()
        ->and($learn(60, 40)['a']['proven'])->toBeTrue()
        ->and($learn(60, 40)['b']['proven'])->toBeFalse();
});

it('ignores results recorded under segments it does not declare', function () {
    $with = (new LinUcb)->learn(byDevice(), [
        'mobile' => ['a' => binary(100, 30)],
        'tablet' => ['a' => binary(900, 900)],
        '*' => ['a' => binary(900, 900)],
        'mobile|es' => ['a' => binary(900, 900)],
    ], 1);
    $without = (new LinUcb)->learn(byDevice(), ['mobile' => ['a' => binary(100, 30)]], 1);

    expect($with->payload)->toBe($without->payload);
});

it('models the amount for numeric rewards', function () {
    $experiment = experiment(['policy' => 'linucb', 'reward' => 'numeric', 'options' => ['lambda' => 1]]);

    // 99 impressions worth 990 in all, and no attributes: 990 / (99 + 1).
    $model = (new LinUcb)->learn($experiment, ['*' => ['a' => numeric(99, array_fill(0, 30, 33.0))]], 1)->payload['variants']['a'];

    expect($model['theta'])->toBe([9.9])->and($model['inverse'])->toBe([[0.01]]);
});

it('models the rate for binary rewards, whatever amounts were recorded', function () {
    $model = (new LinUcb)->learn(experiment(['policy' => 'linucb']), ['*' => ['a' => new ArmStats(99, 30, 990, 32670)]], 1)->payload['variants']['a'];

    expect($model['theta'])->toBe([0.3]);
});

$cases = [];

foreach (json_decode(file_get_contents(__DIR__.'/../fixtures/linear.json'), true) as $case) {
    foreach ($case['picks'] as [$attributes, $random, $expected]) {
        $cases["{$case['name']}: ".json_encode($attributes)." at {$random}"] = [$case, $attributes, $random, $expected];
    }
}

it('picks like every other implementation', function (array $case, array $attributes, float|int $random, string $expected) {
    $variants = array_values(array_unique([$case['control'], ...array_keys($case['payload']['variants'])]));
    $experiment = new Experiment('hero', $variants, $case['control'], 'goal', policy: 'linucb', segments: $case['segments']);
    $snapshot = new Snapshot('hero', Snapshot::LINEAR, 1, $case['control'], $case['payload']);

    expect((new LinearSelector)->select($snapshot, $experiment, new Context(attributes: $attributes), (float) $random))->toBe($expected);
})->with($cases);

it('never picks a variant the experiment no longer has', function () {
    $model = ['theta' => [9.0], 'inverse' => [[1.0]], 'proven' => true];
    $experiment = new Experiment('hero', ['a', 'b'], 'a', 'goal');
    $snapshot = new Snapshot('hero', Snapshot::LINEAR, 1, 'a', ['alpha' => 1.0, 'variants' => ['gone' => $model, 'b' => ['theta' => [0.1], 'inverse' => [[1.0]], 'proven' => true]]]);
    $selector = new LinearSelector;

    expect($selector->select($snapshot, $experiment, new Context, 0.9))->toBe('b')
        ->and($selector->serves($snapshot, $experiment, new Context, 'gone'))->toBeFalse()
        ->and($selector->serves($snapshot, $experiment, new Context, 'b'))->toBeTrue()
        ->and($selector->serves($snapshot, $experiment, new Context, 'a'))->toBeFalse();
});

it('gives the control for a snapshot without a payload', function () {
    $experiment = new Experiment('hero', ['a', 'b'], 'b', 'goal');
    $snapshot = new Snapshot('hero', Snapshot::LINEAR, 1, 'b', []);

    expect((new LinearSelector)->select($snapshot, $experiment, new Context, 0.5))->toBe('b')
        ->and((new LinearSelector)->serves($snapshot, $experiment, new Context, 'a'))->toBeFalse();
});

it('uses an exploration weight of one when the snapshot names none', function () {
    $experiment = new Experiment('hero', ['a', 'b'], 'a', 'goal');
    // a is certain of 0.5; b expects 0.2 and is uncertain by 0.4: only with the weight does b win.
    $snapshot = new Snapshot('hero', Snapshot::LINEAR, 1, 'a', ['variants' => [
        'a' => ['theta' => [0.5], 'inverse' => [[0.0]], 'proven' => true],
        'b' => ['theta' => [0.2], 'inverse' => [[0.16]], 'proven' => true],
    ]]);

    expect((new LinearSelector)->select($snapshot, $experiment, new Context, 0.5))->toBe('b');
});

it('ignores a model whose matrix is for another number of features', function () {
    $experiment = new Experiment('hero', ['a', 'b'], 'a', 'goal');
    $snapshot = new Snapshot('hero', Snapshot::LINEAR, 1, 'a', ['alpha' => 1.0, 'variants' => [
        'a' => ['theta' => [0.1], 'inverse' => [[1.0]], 'proven' => true],
        'b' => ['theta' => [9.0], 'inverse' => [[1.0, 0.0], [0.0, 1.0]], 'proven' => true],
    ]]);

    expect((new LinearSelector)->select($snapshot, $experiment, new Context, 0.9))->toBe('a');
});

it('learns which variant is best for which visitors', function () {
    // Mobile visitors convert on b, desktop visitors on a, and c is poor everywhere.
    $rates = ['mobile' => ['a' => 0.04, 'b' => 0.30, 'c' => 0.02], 'desktop' => ['a' => 0.25, 'b' => 0.03, 'c' => 0.02]];
    $experiment = byDevice(['options' => ['alpha' => 0.5]]);
    $store = new ArrayStatsStore(3600);
    $aggregator = new StatsAggregator($store);
    $learner = new LinUcb;
    $selector = new LinearSelector;
    $random = sampler(5);
    $now = 1_800_000_000;
    $served = ['mobile' => ['a' => 0, 'b' => 0, 'c' => 0], 'desktop' => ['a' => 0, 'b' => 0, 'c' => 0]];

    for ($round = 0; $round < 30; $round++) {
        $time = $now + $round * 3600;
        $snapshot = $learner->learn($experiment, $aggregator->aggregate($experiment, $time), $time);

        for ($visitor = 0; $visitor < 600; $visitor++) {
            $device = $random->uniform() < 0.5 ? 'mobile' : 'desktop';
            $variant = $selector->select($snapshot, $experiment, new Context(attributes: ['device' => $device]), $random->uniform());
            $converted = $random->uniform() < $rates[$device][$variant];
            $store->record('hero', $device, $variant, impressions: 1, rewards: (int) $converted, at: $time);

            if ($round >= 15) {
                $served[$device][$variant]++;
            }
        }
    }

    expect($served['mobile']['b'] / array_sum($served['mobile']))->toBeGreaterThan(0.95)
        ->and($served['desktop']['a'] / array_sum($served['desktop']))->toBeGreaterThan(0.95);
});

it('reads every segment, whichever comes first', function () {
    // The undeclared segment and the one without this variant come before the real one.
    $with = (new LinUcb)->learn(byDevice(), [
        'tablet' => ['a' => binary(900, 900)],
        'desktop' => ['b' => binary(50, 5)],
        'mobile' => ['a' => binary(100, 30)],
    ], 1)->payload['variants']['a'];
    $without = (new LinUcb)->learn(byDevice(), ['mobile' => ['a' => binary(100, 30)]], 1)->payload['variants']['a'];

    expect($with)->toBe($without)->and($with['proven'])->toBeTrue();
});

it('changes its choice with a bigger exploration weight in the snapshot', function () {
    $experiment = new Experiment('hero', ['a', 'b'], 'a', 'goal');
    $models = [
        'a' => ['theta' => [0.5], 'inverse' => [[0.0]], 'proven' => true],
        'b' => ['theta' => [0.2], 'inverse' => [[0.04]], 'proven' => true],
    ];
    $with = fn (?float $alpha) => (new LinearSelector)->select(
        new Snapshot('hero', Snapshot::LINEAR, 1, 'a', ($alpha === null ? [] : ['alpha' => $alpha]) + ['variants' => $models]),
        $experiment,
        new Context,
        0.5,
    );

    // b's estimate is 0.2 with an uncertainty of 0.2: it needs a weight of more than 1.5.
    expect($with(null))->toBe('a')
        ->and($with(1.0))->toBe('a')
        ->and($with(2.0))->toBe('b');
});
