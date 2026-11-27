<?php

namespace Forcada\Bandit;

/**
 * Accumulated results of one variant. Values are floats because decay weights them.
 */
final readonly class ArmStats
{
    public function __construct(
        public float $impressions = 0.0,
        public float $rewards = 0.0,
        public float $rewardSum = 0.0,
        public float $rewardSquares = 0.0,
    ) {}

    public function plus(self $other, float $weight = 1.0): self
    {
        return new self(
            $this->impressions + $other->impressions * $weight,
            $this->rewards + $other->rewards * $weight,
            $this->rewardSum + $other->rewardSum * $weight,
            $this->rewardSquares + $other->rewardSquares * $weight,
        );
    }

    /**
     * Mean reward per impression: conversion rate for binary goals, value per impression for numeric ones.
     */
    public function mean(RewardType $type): float
    {
        if ($this->impressions <= 0.0) {
            return 0.0;
        }

        return ($type === RewardType::Binary ? $this->rewards : $this->rewardSum) / $this->impressions;
    }

    /**
     * Variance of the reward per impression, counting impressions without a reward as zero.
     */
    public function variance(): float
    {
        if ($this->impressions <= 0.0) {
            return 0.0;
        }

        $mean = $this->rewardSum / $this->impressions;

        return max($this->rewardSquares / $this->impressions - $mean * $mean, 0.0);
    }
}
