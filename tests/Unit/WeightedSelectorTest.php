<?php

use Forcada\Bandit\Context;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Selectors\WeightedSelector;
use Forcada\Bandit\Snapshot;

$cases = [];

foreach (json_decode(file_get_contents(__DIR__.'/../fixtures/selector.json'), true) as $case) {
    foreach ($case['picks'] as [$random, $expected]) {
        $cases["{$case['name']} at {$random}"] = [$case['control'], $case['payload'], $random, $expected, $case['segments'] ?? [], $case['attributes'] ?? []];
    }
}

it('picks like every other implementation', function (string $control, array $payload, float|int $random, string $expected, array $segments, array $attributes) {
    $variants = array_unique(array_merge([$control], ...array_values(array_map('array_keys', $payload))));
    $experiment = new Experiment('hero', array_values($variants), $control, 'goal', segments: $segments);
    $snapshot = new Snapshot('hero', Snapshot::WEIGHTS, 1, $control, $payload);

    expect((new WeightedSelector)->select($snapshot, $experiment, new Context(attributes: $attributes), (float) $random))->toBe($expected);
})->with($cases);

it('never picks a variant the experiment no longer has', function () {
    $experiment = new Experiment('hero', ['a', 'b'], 'a', 'goal');
    $snapshot = new Snapshot('hero', Snapshot::WEIGHTS, 1, 'a', ['*' => [
        'a' => ['weight' => 0.1, 'status' => 'active'],
        'gone' => ['weight' => 0.9, 'status' => 'active'],
    ]]);

    expect((new WeightedSelector)->select($snapshot, $experiment, new Context, 0.99))->toBe('a')
        ->and((new WeightedSelector)->serves($snapshot, $experiment, new Context, 'gone'))->toBeFalse();
});

it('keeps serving held variants unless they are retired', function () {
    $experiment = new Experiment('hero', ['a', 'b', 'c'], 'a', 'goal');
    $snapshot = new Snapshot('hero', Snapshot::WEIGHTS, 1, 'a', ['*' => [
        'a' => ['weight' => 1, 'status' => 'winner'],
        'b' => ['weight' => 0, 'status' => 'retired'],
        'c' => ['weight' => 0, 'status' => 'active'],
    ]]);
    $selector = new WeightedSelector;

    expect($selector->serves($snapshot, $experiment, new Context, 'a'))->toBeTrue()
        ->and($selector->serves($snapshot, $experiment, new Context, 'b'))->toBeFalse()
        ->and($selector->serves($snapshot, $experiment, new Context, 'c'))->toBeTrue()
        ->and($selector->serves($snapshot, $experiment, new Context, 'nope'))->toBeFalse();
});
