<?php

namespace Forcada\Bandit\Policies;

use Forcada\Bandit\Contracts\Allocator;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Math\ProbabilityOfBest;

/**
 * Gives each variant a share of traffic equal to its probability of being the best.
 *
 * Options: draws (default 10000).
 */
final class ThompsonSampling implements Allocator
{
    public function __construct(private readonly ProbabilityOfBest $probability) {}

    public function allocate(array $arms, Experiment $experiment): array
    {
        return $this->probability->compute($arms, $experiment->reward, (int) ($experiment->options['draws'] ?? 10000));
    }
}
