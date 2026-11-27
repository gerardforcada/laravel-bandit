<?php

namespace Forcada\Bandit\Policies;

use Forcada\Bandit\Contracts\Allocator;
use Forcada\Bandit\Contracts\Learner;
use Forcada\Bandit\Experiment;
use Forcada\Bandit\Math\ProbabilityOfBest;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Resolves the learner for an experiment's policy. A policy class is either a Learner
 * or an Allocator, which is wrapped in a WeightsLearner.
 */
final class PolicyRegistry
{
    /**
     * @param  array<string, class-string>  $policies  name => class
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $policies,
    ) {}

    public function learner(Experiment $experiment): Learner
    {
        $class = $this->policies[$experiment->policy]
            ?? throw new InvalidArgumentException("Unknown policy [{$experiment->policy}] in experiment [{$experiment->name}].");

        $policy = $this->container->make($class);

        return match (true) {
            $policy instanceof Learner => $policy,
            $policy instanceof Allocator => new WeightsLearner($policy, $this->container->make(ProbabilityOfBest::class)),
            default => throw new InvalidArgumentException("Policy [{$class}] must implement Learner or Allocator."),
        };
    }
}
