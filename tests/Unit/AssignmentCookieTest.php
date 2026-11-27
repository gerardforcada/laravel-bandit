<?php

use Forcada\Bandit\Http\AssignmentCookie;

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
