<?php

namespace Forcada\Bandit;

/**
 * The serialisable output of a learner: everything a selector needs to choose a variant.
 */
final readonly class Snapshot
{
    public const ALL = '*';

    public const WEIGHTS = 'weights';

    /**
     * @param  array<string, mixed>  $payload  Type specific. For "weights":
     *                                         segment => variant => ['weight' => float, 'status' => string].
     */
    public function __construct(
        public string $experiment,
        public string $type,
        public int $version,
        public string $control,
        public array $payload,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['experiment'],
            (string) $data['type'],
            (int) $data['version'],
            (string) $data['control'],
            (array) $data['payload'],
        );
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
