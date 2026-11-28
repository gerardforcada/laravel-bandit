<?php

use Forcada\Bandit\Http\AssignmentCookie;
use Forcada\Bandit\Http\TrialCookie;

$cases = json_decode(file_get_contents(__DIR__.'/../fixtures/cookie.json'), true);

it('encodes assignments like every other implementation', function (array $assignments, string $value) {
    expect(AssignmentCookie::encode($assignments))->toBe($value);
})->with($cases);

it('decodes what it encodes', function (array $assignments, string $value) {
    expect(AssignmentCookie::decode($value))->toEqual($assignments);
})->with($cases);

it('drops anything that is not a pair', function () {
    expect(AssignmentCookie::decode('x~home.b~.~a.b.c~<script>.a'))->toBe(['home' => 'b'])
        ->and(AssignmentCookie::decode(null))->toBe([]);
});

$trials = json_decode(file_get_contents(__DIR__.'/../fixtures/trials.json'), true);

it('encodes and decodes trials like every other implementation', function (array $trials, string $value) {
    expect(TrialCookie::encode($trials))->toBe($value)
        ->and(TrialCookie::decode($value))->toEqual($trials);
})->with($trials);

it('drops trial entries that are malformed', function () {
    expect(TrialCookie::decode('hero.b~hero.b.soon~.b.5~plan.x.1800000000~plan.y'))
        ->toBe(['plan' => ['variant' => 'x', 'until' => 1800000000]]);
});

it('decodes in the order of the experiment names', function () {
    expect(AssignmentCookie::decode('pricing.a~home.b'))->toBe(['home' => 'b', 'pricing' => 'a'])
        ->and(TrialCookie::decode('pricing.a.5~home.b.9'))->toBe([
            'home' => ['variant' => 'b', 'until' => 9],
            'pricing' => ['variant' => 'a', 'until' => 5],
        ]);
});

it('keeps the last of two entries for the same experiment', function () {
    expect(AssignmentCookie::decode('hero.a~hero.b'))->toBe(['hero' => 'b'])
        ->and(TrialCookie::decode(null))->toBe([]);
});
