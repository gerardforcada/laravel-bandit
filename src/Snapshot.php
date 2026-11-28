<?php

namespace Forcada\Bandit;

/**
 * The serialisable output of a learner: everything a selector needs to choose a variant.
 */
final readonly class Snapshot
{
    public const ALL = '*';

    public const WEIGHTS = 'weights';

    public const LINEAR = 'linear';

    /**
     * @param  array<string, mixed>  $payload  Type specific. For "weights":
     *                                         segment => variant => ['weight' => float, 'status' => string].
     *                                         For "linear": ['alpha' => float, 'variants' => variant =>
     *                                         ['theta' => list<float>, 'inverse' => list<list<float>>, 'proven' => bool]].
     */
    public function __construct(
        public string $experiment,
        public string $type,
        public int $version,
        public string $control,
        public array $payload,
    ) {}

    /**
     * The snapshot of an experiment the learner has not seen yet: every variant gets the
     * same share, so results are collected from the first visitor.
     */
    public static function even(Experiment $experiment): self
    {
        $entry = ['weight' => round(1 / count($experiment->variants), 6), 'status' => VariantStatus::Active->value];

        return new self($experiment->name, self::WEIGHTS, 0, $experiment->control, [
            self::ALL => array_fill_keys($experiment->variants, $entry),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['experiment'], $data['type'], $data['version'], $data['control'], $data['payload']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'experiment' => $this->experiment,
            'type' => $this->type,
            'version' => $this->version,
            'control' => $this->control,
            'payload' => $this->payload,
        ];
    }
}
