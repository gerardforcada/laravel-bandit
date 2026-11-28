<?php

use Forcada\Bandit\Experiment;
use Forcada\Bandit\RewardType;
use Forcada\Bandit\Snapshot;
use Forcada\Bandit\UnknownExperiment;

it('builds from a definition and defaults', function () {
    $experiment = Experiment::fromArray('hero', [
        'variants' => ['a', 'b'],
        'goal' => 'signup',
        'rules' => ['retire_below' => 0.01],
    ], [
        'reward' => 'numeric',
        'policy' => 'ucb1',
        'attribution_window' => 600,
        'rules' => ['min_impressions' => 50, 'retire_below' => null, 'winner_above' => 0.9],
        'decay' => ['half_life' => 3600, 'window' => null],
    ]);

    expect($experiment->control)->toBe('a')
        ->and($experiment->reward)->toBe(RewardType::Numeric)
        ->and($experiment->policy)->toBe('ucb1')
        ->and($experiment->window)->toBe(600)
        ->and($experiment->minImpressions)->toBe(50)
        ->and($experiment->retireBelow)->toBe(0.01)
        ->and($experiment->winnerAbove)->toBe(0.9)
        ->and($experiment->halfLife)->toBe(3600)
        ->and($experiment->statsWindow)->toBeNull()
        ->and($experiment->enabled)->toBeTrue();
});

it('reads the enabled flag from booleans and env style strings', function (mixed $value, bool $expected) {
    $experiment = Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'enabled' => $value]);

    expect($experiment->enabled)->toBe($expected);
})->with([[true, true], [false, false], ['false', false], ['0', false], ['true', true], [1, true]]);

it('rejects invalid definitions', function (array $definition) {
    Experiment::fromArray('hero', $definition);
})->throws(InvalidArgumentException::class)->with([
    'no variants' => [['goal' => 'g']],
    'duplicate variants' => [['variants' => ['a', 'a'], 'goal' => 'g']],
    'variant with a dot' => [['variants' => ['a.b'], 'goal' => 'g']],
    'numeric variant' => [['variants' => ['1', '2'], 'goal' => 'g']],
    'unknown control' => [['variants' => ['a'], 'control' => 'z', 'goal' => 'g']],
    'no goal' => [['variants' => ['a']]],
    'no window' => [['variants' => ['a'], 'goal' => 'g', 'attribution_window' => 0]],
]);

it('rejects invalid names', function () {
    Experiment::fromArray('home hero', ['variants' => ['a'], 'goal' => 'g']);
})->throws(InvalidArgumentException::class);

it('starts from an even split', function () {
    $snapshot = Snapshot::even(Experiment::fromArray('hero', ['variants' => ['a', 'b', 'c'], 'control' => 'b', 'goal' => 'g']));

    expect($snapshot->version)->toBe(0)
        ->and($snapshot->control)->toBe('b')
        ->and($snapshot->type)->toBe('weights')
        ->and($snapshot->payload)->toBe(['*' => [
            'a' => ['weight' => 0.333333, 'status' => 'active'],
            'b' => ['weight' => 0.333333, 'status' => 'active'],
            'c' => ['weight' => 0.333333, 'status' => 'active'],
        ]]);
});

it('knows its variants', function () {
    $experiment = Experiment::fromArray('hero', ['variants' => ['a', 'b'], 'goal' => 'g']);

    expect($experiment->has('a'))->toBeTrue()
        ->and($experiment->has('c'))->toBeFalse()
        ->and($experiment->has('0'))->toBeFalse();
});

it('takes the definition over the defaults, key by key', function () {
    $experiment = Experiment::fromArray('hero', [
        'variants' => ['a', 'b'],
        'goal' => 'g',
        'options' => ['epsilon' => 0.5],
        'decay' => ['window' => 60],
    ], [
        'options' => ['epsilon' => 0.1, 'draws' => 500],
        'decay' => ['half_life' => 30, 'window' => 90],
        'rules' => ['min_impressions' => 7],
    ]);

    expect($experiment->options)->toBe(['epsilon' => 0.5, 'draws' => 500])
        ->and($experiment->halfLife)->toBe(30)
        ->and($experiment->statsWindow)->toBe(60)
        ->and($experiment->minImpressions)->toBe(7)
        ->and($experiment->policy)->toBe('thompson')
        ->and($experiment->window)->toBe(86400)
        ->and($experiment->reward)->toBe(RewardType::Binary);
});

it('names the experiment in its error for an unknown one', function () {
    expect((new UnknownExperiment('nope'))->getMessage())->toBe('Unknown experiment [nope].');
});

it('rejects an unknown reward type', function () {
    Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'reward' => 'stars']);
})->throws(ValueError::class);
