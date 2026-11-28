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
     * The value an attribute takes in a segment when the visitor's is not a declared one.
     */
    public const OTHER = 'other';

    /**
     * Segments multiply: every attribute adds its values, plus "other", to the product.
     */
    private const MAX_SEGMENTS = 500;

    private const MAX_SEGMENT_LENGTH = 100;

    /**
     * @param  list<string>  $variants
     * @param  array<string, mixed>  $options  Policy options.
     * @param  int  $window  Seconds a reward is attributed to an impression.
     * @param  int  $minImpressions  Impressions a variant needs before the promotion rules judge it.
     * @param  float|null  $retireBelow  Retire a variant whose probability of being best falls below this.
     * @param  float|null  $winnerAbove  Declare a winner once its probability of being best reaches this.
     * @param  int|null  $halfLife  Seconds after which past results count half.
     * @param  int|null  $statsWindow  Seconds of past results taken into account.
     * @param  array<string, list<string>>  $segments  Visitor attributes that split the results,
     *                                                 each with the values it is told apart by.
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
        public array $segments = [],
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

        $this->validateSegments();
    }

    private function validateSegments(): void
    {
        $count = 1;
        $length = max(count($this->segments) - 1, 0);

        foreach ($this->segments as $attribute => $values) {
            $valid = is_string($attribute) && preg_match(self::NAME, $attribute)
                && is_array($values) && $values !== [] && array_is_list($values)
                && count(array_unique($values)) === count($values)
                && array_filter($values, fn (mixed $value) => ! is_string($value) || ! preg_match(self::NAME, $value) || $value === self::OTHER) === [];

            if (! $valid) {
                throw new InvalidArgumentException("Experiment [{$this->name}] has an invalid segment attribute [{$attribute}].");
            }

            $count *= count($values) + 1;
            $length += max(array_map(strlen(...), [...$values, self::OTHER]));
        }

        if ($count > self::MAX_SEGMENTS || $length > self::MAX_SEGMENT_LENGTH) {
            throw new InvalidArgumentException("Experiment [{$this->name}] declares too many or too long segments.");
        }
    }

    /**
     * The segment a visitor with these attributes belongs to: the value of each declared
     * attribute, joined by "|", with "other" for a value that is missing, not text or not
     * declared.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function segment(array $attributes): string
    {
        if ($this->segments === []) {
            return Snapshot::ALL;
        }

        $parts = [];

        foreach ($this->segments as $attribute => $values) {
            $value = $attributes[$attribute] ?? null;

            $parts[] = is_string($value) && in_array($value, $values, true) ? $value : self::OTHER;
        }

        return implode('|', $parts);
    }

    /**
     * Every segment the declaration can produce.
     *
     * @return list<string>
     */
    public function segmentKeys(): array
    {
        if ($this->segments === []) {
            return [Snapshot::ALL];
        }

        $keys = [''];

        foreach ($this->segments as $values) {
            $next = [];

            foreach ($keys as $key) {
                foreach ([...$values, self::OTHER] as $value) {
                    $next[] = $key === '' ? $value : "{$key}|{$value}";
                }
            }

            $keys = $next;
        }

        return $keys;
    }

    /**
     * The attribute values a segment stands for, or null when it is not one of this
     * experiment's, as with results recorded under an earlier declaration.
     *
     * @return array<string, string>|null
     */
    public function attributesOf(string $segment): ?array
    {
        $parts = explode('|', $segment);

        if ($this->segments === [] || count($parts) !== count($this->segments)) {
            return null;
        }

        $attributes = [];

        foreach (array_keys($this->segments) as $index => $attribute) {
            if ($parts[$index] !== self::OTHER && ! in_array($parts[$index], $this->segments[$attribute], true)) {
                return null;
            }

            $attributes[$attribute] = $parts[$index];
        }

        return $attributes;
    }

    /**
     * A visitor's attributes as numbers, for policies that model them: a constant 1, then
     * for each declared value of each attribute a 1 when the visitor has it and a 0 when
     * not. A value that is missing or not declared leaves its attribute all zeros.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<float>
     */
    public function features(array $attributes): array
    {
        $features = [1.0];

        foreach ($this->segments as $attribute => $values) {
            foreach ($values as $value) {
                $features[] = ($attributes[$attribute] ?? null) === $value ? 1.0 : 0.0;
            }
        }

        return $features;
    }

    /**
     * The features of everyone in a segment, or null when it is not one of this experiment's.
     *
     * @return list<float>|null
     */
    public function featuresOf(string $segment): ?array
    {
        if ($this->segments === []) {
            return $segment === Snapshot::ALL ? [1.0] : null;
        }

        $attributes = $this->attributesOf($segment);

        return $attributes === null ? null : $this->features($attributes);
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
            segments: array_map(fn (mixed $values) => is_array($values) ? array_values($values) : $values, (array) ($definition['segments'] ?? [])),
        );
    }

    public function has(string $variant): bool
    {
        return in_array($variant, $this->variants, true);
    }
}
