<?php

namespace Forcada\Bandit\Trials;

/**
 * One exposure of a visitor to a variant, open for rewards during the attribution window.
 */
final readonly class Trial
{
    public function __construct(
        public string $variant,
        public string $segment,
        public int $startedAt,
    ) {}
}
