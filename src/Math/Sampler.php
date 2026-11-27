<?php

namespace Forcada\Bandit\Math;

use Random\Randomizer;

/**
 * Draws from the distributions the policies need.
 */
final class Sampler
{
    private ?float $spare = null;

    public function __construct(private readonly Randomizer $randomizer) {}

    /**
     * Uniform in [0, 1).
     */
    public function uniform(): float
    {
        return $this->randomizer->nextFloat();
    }

    /**
     * Standard normal, by the Box-Muller transform.
     */
    public function normal(): float
    {
        if ($this->spare !== null) {
            $value = $this->spare;
            $this->spare = null;

            return $value;
        }

        $radius = sqrt(-2.0 * log(1.0 - $this->uniform()));
        $angle = 2.0 * M_PI * $this->uniform();
        $this->spare = $radius * sin($angle);

        return $radius * cos($angle);
    }

    /**
     * Gamma with the given shape and unit scale, by Marsaglia and Tsang's method.
     */
    public function gamma(float $shape): float
    {
        if ($shape < 1.0) {
            return $this->gamma($shape + 1.0) * (1.0 - $this->uniform()) ** (1.0 / $shape);
        }

        $d = $shape - 1.0 / 3.0;
        $c = 1.0 / sqrt(9.0 * $d);

        while (true) {
            do {
                $x = $this->normal();
                $v = 1.0 + $c * $x;
            } while ($v <= 0.0);

            $v = $v * $v * $v;
            $u = 1.0 - $this->uniform();

            if (log($u) < 0.5 * $x * $x + $d - $d * $v + $d * log($v)) {
                return $d * $v;
            }
        }
    }

    public function beta(float $alpha, float $beta): float
    {
        $x = $this->gamma($alpha);
        $y = $this->gamma($beta);

        return $x + $y > 0.0 ? $x / ($x + $y) : 0.5;
    }
}
