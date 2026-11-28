<?php

namespace Forcada\Bandit;

/**
 * What is known about the visitor a variant is being chosen for.
 */
final readonly class Context
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public ?string $visitorId = null,
        public bool $bot = false,
        public array $attributes = [],
    ) {}

    /**
     * The segment this visitor's stats and weights are kept under.
     */
    public function segment(Experiment $experiment): string
    {
        return $experiment->segment($this->attributes);
    }
}
