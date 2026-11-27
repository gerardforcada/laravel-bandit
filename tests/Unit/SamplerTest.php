<?php

use function Forcada\Bandit\Tests\Unit\sampler;

function moments(callable $draw, int $count = 40000): array
{
    $sum = $squares = 0.0;

    for ($i = 0; $i < $count; $i++) {
        $value = $draw();
        $sum += $value;
        $squares += $value * $value;
    }

    $mean = $sum / $count;

    return [$mean, $squares / $count - $mean * $mean];
}

it('draws standard normals', function () {
    $sampler = sampler();
    [$mean, $variance] = moments(fn () => $sampler->normal());

    expect($mean)->toEqualWithDelta(0.0, 0.02)->and($variance)->toEqualWithDelta(1.0, 0.03);
});

it('draws gammas of any shape', function (float $shape) {
    $sampler = sampler();
    [$mean, $variance] = moments(fn () => $sampler->gamma($shape));

    expect($mean)->toEqualWithDelta($shape, $shape * 0.03)
        ->and($variance)->toEqualWithDelta($shape, $shape * 0.08);
})->with([0.3, 1.0, 2.5, 40.0, 5000.0]);

it('draws betas', function (float $alpha, float $beta) {
    $sampler = sampler();
    [$mean, $variance] = moments(fn () => $sampler->beta($alpha, $beta));
    $expectedMean = $alpha / ($alpha + $beta);
    $expectedVariance = $alpha * $beta / (($alpha + $beta) ** 2 * ($alpha + $beta + 1));

    expect($mean)->toEqualWithDelta($expectedMean, 0.01)
        ->and($variance)->toEqualWithDelta($expectedVariance, $expectedVariance * 0.1);
})->with([[1.0, 1.0], [0.5, 0.5], [3.0, 17.0], [120.0, 880.0]]);

it('keeps betas inside the unit interval', function () {
    $sampler = sampler();

    for ($i = 0; $i < 5000; $i++) {
        expect($sampler->beta(0.2, 0.2))->toBeGreaterThanOrEqual(0.0)->toBeLessThanOrEqual(1.0);
    }
});

it('is reproducible from a seed', function () {
    expect(sampler(7)->beta(2.0, 3.0))->toBe(sampler(7)->beta(2.0, 3.0));
});
