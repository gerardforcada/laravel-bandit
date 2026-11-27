<?php

namespace Forcada\Bandit;

use InvalidArgumentException;

final readonly class Experiment
{
    /**
     * Names start with a letter, so they are never mistaken for array indexes or JSON lists.
     */
    private const NAME = '/^[A-Za-z][A-Za-z0-9_-]*$/';

    /**
     * @param  list<string>  $variants
     * @param  array<string, mixed>  $options  Policy options.
     * @param  int  $window  Seconds a reward is attributed to an impression.
     * @param  int  $minImpressions  Impressions a variant needs before the promotion rules judge it.
     * @param  float|null  $retireBelow  Retire a variant whose probability of being best falls below this.
     * @param  float|null  $winnerAbove  Declare a winner once its probability of being best reaches this.
     * @param  int|null  $halfLife  Seconds after which past results count half.
     * @param  int|null  $statsWindow  Seconds of past results taken into account.
     */
    public function __construct(
        public string $name,
        public array $variants,
        public string $control,
        public string $goal,
        public RewardType $reward = RewardType::Binary,
        public bool $enabled = true,
        public string $policy = 'thompson',
        public array $options = [],
        public int $window = 86400,
        public int $minImpressions = 100,
        public ?float $retireBelow = null,
        public ?float $winnerAbove = null,
        public ?int $halfLife = null,
        public ?int $statsWindow = null,
    ) {
        if (! preg_match(self::NAME, $name)) {
            throw new InvalidArgumentException("Invalid experiment name [{$name}].");
        }

        if ($variants === [] || ! array_is_list($variants) || count(array_unique($variants)) !== count($variants)) {
            throw new InvalidArgumentException("Experiment [{$name}] needs a list of unique variants.");
        }

        foreach ($variants as $variant) {
            if (! is_string($variant) || ! preg_match(self::NAME, $variant)) {
                throw new InvalidArgumentException("Experiment [{$name}] has an invalid variant name.");
            }
        }

        if (! in_array($control, $variants, true)) {
            throw new InvalidArgumentException("Control [{$control}] is not a variant of experiment [{$name}].");
        }

        if ($goal === '') {
            throw new InvalidArgumentException("Experiment [{$name}] needs a goal.");
        }

        if ($window < 1) {
            throw new InvalidArgumentException("Experiment [{$name}] needs a positive attribution window.");
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $defaults
     */
    public static function fromArray(string $name, array $definition, array $defaults = []): self
    {
        $variants = array_values((array) ($definition['variants'] ?? []));
        $rules = array_replace((array) ($defaults['rules'] ?? []), (array) ($definition['rules'] ?? []));
        $decay = array_replace((array) ($defaults['decay'] ?? []), (array) ($definition['decay'] ?? []));
        $value = fn (string $key, mixed $fallback) => $definition[$key] ?? $defaults[$key] ?? $fallback;
        $nullable = fn (mixed $number, string $type) => $number === null ? null : ($type === 'int' ? (int) $number : (float) $number);

        return new self(
            name: $name,
            variants: $variants,
            control: (string) ($definition['control'] ?? $variants[0] ?? ''),
            goal: (string) ($definition['goal'] ?? ''),
            reward: RewardType::from((string) $value('reward', RewardType::Binary->value)),
            enabled: filter_var($definition['enabled'] ?? true, FILTER_VALIDATE_BOOL),
            policy: (string) $value('policy', 'thompson'),
            options: array_replace((array) ($defaults['options'] ?? []), (array) ($definition['options'] ?? [])),
            window: (int) $value('attribution_window', 86400),
            minImpressions: (int) ($rules['min_impressions'] ?? 100),
            retireBelow: $nullable($rules['retire_below'] ?? null, 'float'),
            winnerAbove: $nullable($rules['winner_above'] ?? null, 'float'),
            halfLife: $nullable($decay['half_life'] ?? null, 'int'),
            statsWindow: $nullable($decay['window'] ?? null, 'int'),
        );
    }

    public function has(string $variant): bool
    {
        return in_array($variant, $this->variants, true);
    }
}
