<?php

namespace Forcada\Bandit\Math;

use InvalidArgumentException;

/**
 * The little linear algebra the contextual policy needs, on plain arrays of floats.
 */
final class Matrix
{
    /**
     * @return list<list<float>> the identity matrix of the given size, times a factor
     */
    public static function identity(int $size, float $scale = 1.0): array
    {
        $matrix = [];

        for ($row = 0; $row < $size; $row++) {
            $matrix[] = array_fill(0, $size, 0.0);
            $matrix[$row][$row] = $scale;
        }

        return $matrix;
    }

    /**
     * Add weight times the outer product of a vector with itself.
     *
     * @param  list<list<float>>  $matrix
     * @param  list<float>  $vector
     * @return list<list<float>>
     */
    public static function addOuter(array $matrix, array $vector, float $weight): array
    {
        foreach ($vector as $row => $a) {
            foreach ($vector as $column => $b) {
                $matrix[$row][$column] += $weight * $a * $b;
            }
        }

        return $matrix;
    }

    /**
     * @param  list<list<float>>  $matrix
     * @param  list<float>  $vector
     * @return list<float>
     */
    public static function multiply(array $matrix, array $vector): array
    {
        return array_map(fn (array $row) => self::dot($row, $vector), $matrix);
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function dot(array $a, array $b): float
    {
        $sum = 0.0;

        foreach ($a as $index => $value) {
            $sum += $value * $b[$index];
        }

        return $sum;
    }

    /**
     * The inverse of a square matrix, by Gauss-Jordan elimination with partial pivoting.
     *
     * @param  list<list<float>>  $matrix
     * @return list<list<float>>
     */
    public static function inverse(array $matrix): array
    {
        $size = count($matrix);
        $inverse = self::identity($size);

        for ($column = 0; $column < $size; $column++) {
            $pivot = $column;

            for ($row = $column + 1; $row < $size; $row++) {
                if (abs($matrix[$row][$column]) > abs($matrix[$pivot][$column])) {
                    $pivot = $row;
                }
            }

            if (abs($matrix[$pivot][$column]) < 1e-12) {
                throw new InvalidArgumentException('The matrix cannot be inverted.');
            }

            [$matrix[$column], $matrix[$pivot]] = [$matrix[$pivot], $matrix[$column]];
            [$inverse[$column], $inverse[$pivot]] = [$inverse[$pivot], $inverse[$column]];

            $divisor = $matrix[$column][$column];

            for ($index = 0; $index < $size; $index++) {
                $matrix[$column][$index] /= $divisor;
                $inverse[$column][$index] /= $divisor;
            }

            for ($row = 0; $row < $size; $row++) {
                $factor = $matrix[$row][$column];

                if ($row === $column || $factor === 0.0) {
                    continue;
                }

                for ($index = 0; $index < $size; $index++) {
                    $matrix[$row][$index] -= $factor * $matrix[$column][$index];
                    $inverse[$row][$index] -= $factor * $inverse[$column][$index];
                }
            }
        }

        return $inverse;
    }
}
