<?php

use Forcada\Bandit\Math\Matrix;

it('builds a scaled identity', function () {
    expect(Matrix::identity(2))->toBe([[1.0, 0.0], [0.0, 1.0]])
        ->and(Matrix::identity(3, 2.5))->toBe([[2.5, 0.0, 0.0], [0.0, 2.5, 0.0], [0.0, 0.0, 2.5]])
        ->and(Matrix::identity(0))->toBe([]);
});

it('adds a weighted outer product', function () {
    expect(Matrix::addOuter(Matrix::identity(2), [1.0, 2.0], 3.0))->toBe([[4.0, 6.0], [6.0, 13.0]]);
});

it('multiplies a matrix by a vector and vectors by each other', function () {
    expect(Matrix::multiply([[1.0, 2.0], [3.0, 4.0]], [5.0, 6.0]))->toBe([17.0, 39.0])
        ->and(Matrix::dot([1.0, 2.0, 3.0], [4.0, 5.0, 6.0]))->toBe(32.0)
        ->and(Matrix::dot([], []))->toBe(0.0);
});

it('inverts a matrix', function () {
    $inverse = Matrix::inverse([[4.0, 7.0], [2.0, 6.0]]);

    expect($inverse[0][0])->toEqualWithDelta(0.6, 1e-12)
        ->and($inverse[0][1])->toEqualWithDelta(-0.7, 1e-12)
        ->and($inverse[1][0])->toEqualWithDelta(-0.2, 1e-12)
        ->and($inverse[1][1])->toEqualWithDelta(0.4, 1e-12);
});

it('inverts a matrix that needs its rows swapped', function () {
    // A zero on the diagonal: elimination only works after pivoting.
    $matrix = [[0.0, 2.0, 1.0], [1.0, 1.0, 0.0], [3.0, 0.0, 1.0]];
    $inverse = Matrix::inverse($matrix);

    foreach ([[1.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]] as $row => $expected) {
        $product = Matrix::multiply($matrix, array_column($inverse, $row));

        foreach ($expected as $index => $value) {
            expect($product[$index])->toEqualWithDelta($value, 1e-12);
        }
    }
});

it('picks the largest pivot, whatever its sign', function () {
    // The largest entry of the first column is negative and in the last row.
    $matrix = [[1.0, 2.0], [-4.0, 1.0]];
    $inverse = Matrix::inverse($matrix);

    expect($inverse[0][0])->toEqualWithDelta(1 / 9, 1e-12)
        ->and($inverse[0][1])->toEqualWithDelta(-2 / 9, 1e-12)
        ->and($inverse[1][0])->toEqualWithDelta(4 / 9, 1e-12)
        ->and($inverse[1][1])->toEqualWithDelta(1 / 9, 1e-12);
});

it('inverts the identity and the empty matrix into themselves', function () {
    expect(Matrix::inverse(Matrix::identity(3)))->toBe(Matrix::identity(3))
        ->and(Matrix::inverse([]))->toBe([]);
});

it('refuses a matrix that has no inverse', function (array $matrix) {
    Matrix::inverse($matrix);
})->throws(InvalidArgumentException::class, 'The matrix cannot be inverted.')->with([
    'dependent rows' => [[[1.0, 2.0], [2.0, 4.0]]],
    'all zeros' => [[[0.0, 0.0], [0.0, 0.0]]],
    'a zero that is almost one' => [[[1.0, 0.0], [0.0, 1e-13]]],
]);

it('inverts a matrix whose smallest pivot is just large enough', function () {
    expect(Matrix::inverse([[1.0, 0.0], [0.0, 1e-11]])[1][1])->toEqualWithDelta(1e11, 1.0);
});

it('eliminates with a factor of minus one', function () {
    // The second row holds -1 under the first pivot.
    $inverse = Matrix::inverse([[1.0, 0.0], [-1.0, 1.0]]);

    expect($inverse)->toBe([[1.0, 0.0], [1.0, 1.0]]);
});

it('inverts a matrix whose smallest pivot is exactly the limit', function () {
    expect(Matrix::inverse([[1.0, 0.0], [0.0, 1e-12]])[1][1])->toEqualWithDelta(1e12, 1e3);
});
