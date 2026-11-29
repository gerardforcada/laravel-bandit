<?php

use Forcada\Bandit\Context;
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

it('has one segment for everyone unless it declares some', function () {
    $experiment = Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g']);

    expect($experiment->segments)->toBe([])
        ->and($experiment->segment(['device' => 'mobile']))->toBe('*')
        ->and($experiment->segmentKeys())->toBe(['*'])
        ->and($experiment->attributesOf('*'))->toBeNull()
        ->and((new Context(attributes: ['device' => 'mobile']))->segment($experiment))->toBe('*');
});

it('places a visitor in a segment by the declared attributes', function (array $attributes, string $segment) {
    $experiment = Experiment::fromArray('hero', [
        'variants' => ['a'],
        'goal' => 'g',
        'segments' => ['device' => ['mobile', 'desktop'], 'country' => ['es', 'fr']],
    ]);

    expect($experiment->segment($attributes))->toBe($segment)
        ->and((new Context(attributes: $attributes))->segment($experiment))->toBe($segment);
})->with([
    'both declared' => [['device' => 'mobile', 'country' => 'fr'], 'mobile|fr'],
    'in any order, with extras' => [['plan' => 'pro', 'country' => 'es', 'device' => 'desktop'], 'desktop|es'],
    'a value that is not declared' => [['device' => 'tablet', 'country' => 'es'], 'other|es'],
    'a missing attribute' => [['device' => 'mobile'], 'mobile|other'],
    'nothing known' => [[], 'other|other'],
    'a value that is not text' => [['device' => ['mobile'], 'country' => null], 'other|other'],
    'the word other itself' => [['device' => 'other', 'country' => 'other'], 'other|other'],
    'case matters' => [['device' => 'Mobile', 'country' => 'ES'], 'other|other'],
]);

$placements = json_decode(file_get_contents(__DIR__.'/../fixtures/segments.json'), true);

it('places visitors like every other implementation', function (array $segments, array $attributes, string $segment) {
    $experiment = Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => $segments]);

    expect($experiment->segment($attributes))->toBe($segment);
})->with($placements);

it('lists every segment its declaration can produce', function () {
    $experiment = Experiment::fromArray('hero', [
        'variants' => ['a'],
        'goal' => 'g',
        'segments' => ['device' => ['mobile', 'desktop'], 'country' => ['es']],
    ]);

    expect($experiment->segmentKeys())->toBe(['mobile|es', 'mobile|other', 'desktop|es', 'desktop|other', 'other|es', 'other|other']);

    $single = Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => ['device' => ['mobile']]]);

    expect($single->segmentKeys())->toBe(['mobile', 'other']);
});

it('reads a segment back into its attribute values', function () {
    $experiment = Experiment::fromArray('hero', [
        'variants' => ['a'],
        'goal' => 'g',
        'segments' => ['device' => ['mobile', 'desktop'], 'country' => ['es']],
    ]);

    expect($experiment->attributesOf('mobile|es'))->toBe(['device' => 'mobile', 'country' => 'es'])
        ->and($experiment->attributesOf('other|other'))->toBe(['device' => 'other', 'country' => 'other'])
        ->and($experiment->attributesOf('mobile'))->toBeNull()
        ->and($experiment->attributesOf('mobile|es|x'))->toBeNull()
        ->and($experiment->attributesOf('tablet|es'))->toBeNull()
        ->and($experiment->attributesOf('es|mobile'))->toBeNull()
        ->and($experiment->attributesOf('*'))->toBeNull();
});

it('rejects invalid segment declarations', function (array $segments) {
    Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => $segments]);
})->throws(InvalidArgumentException::class)->with([
    'a list instead of attributes' => [[['mobile', 'desktop']]],
    'an attribute name with a space' => [['the device' => ['mobile']]],
    'no values' => [['device' => []]],
    'values that are not a list' => [['device' => 'mobile']],
    'repeated values' => [['device' => ['mobile', 'mobile']]],
    'a value with a separator' => [['device' => ['mobile|x']]],
    'a value starting with a digit' => [['year' => ['2026']]],
    'a value that is not text' => [['device' => [5]]],
    'the reserved value' => [['device' => ['mobile', 'other']]],
    'too many segments' => [['a' => ['a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7'], 'b' => ['b1', 'b2', 'b3', 'b4', 'b5', 'b6', 'b7'], 'c' => ['c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7']]],
    'too long a segment' => [['a' => [str_repeat('a', 60)], 'b' => [str_repeat('b', 60)]]],
]);

it('accepts as many segments and as long a segment as fit', function () {
    // 499 values and "other" make 500 segments; 49 and 50 characters with a separator make 100.
    $many = Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => ['n' => array_map(fn ($i) => "v{$i}", range(1, 499))]]);
    $long = Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => ['a' => [str_repeat('a', 49)], 'b' => [str_repeat('b', 50)]]]);

    expect($many->segmentKeys())->toHaveCount(500)
        ->and(strlen($long->segmentKeys()[0]))->toBe(100);
});

it('keeps the declared values as a plain list', function () {
    $experiment = Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => ['device' => [3 => 'mobile', 7 => 'desktop']]]);

    expect($experiment->segments)->toBe(['device' => ['mobile', 'desktop']]);
});

it('accepts an attribution window of one second', function () {
    expect(Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'attribution_window' => 1])->window)->toBe(1);
});

it('needs at least a hundred impressions to judge a variant by default', function () {
    expect(Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g'])->minImpressions)->toBe(100);
});

it('rejects a segment one character too long', function () {
    // 50 and 50 characters with a separator make 101.
    Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => ['a' => [str_repeat('a', 50)], 'b' => [str_repeat('b', 50)]]]);
})->throws(InvalidArgumentException::class, 'too many or too long segments');

it('counts the length of "other" when the declared values are shorter', function () {
    // A 60-character value and seven one-letter attributes: 256 segments, and the longest
    // reads the long value and "other" seven times, 60 + 7 x 5 + 7 separators = 102.
    $segments = ['long' => [str_repeat('l', 60)]];

    foreach (range('a', 'g') as $attribute) {
        $segments[$attribute] = ['x'];
    }

    Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => $segments]);
})->throws(InvalidArgumentException::class, 'too many or too long segments');

it('accepts short attributes whose longest segment fits', function () {
    $segments = [];

    foreach (range('a', 'h') as $attribute) {
        $segments[$attribute] = ['x'];
    }

    // 2^8 = 256 segments, the longest 8 x 5 + 7 = 47 characters.
    expect(Experiment::fromArray('hero', ['variants' => ['a'], 'goal' => 'g', 'segments' => $segments])->segmentKeys())->toHaveCount(256);
});
