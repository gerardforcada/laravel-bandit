<?php

namespace Forcada\Bandit\Support;

/**
 * Values kept in the memory of the process. Under PHP-FPM that is one request; on a
 * long-lived worker it is every request the worker serves, so only data that is the same
 * for all visitors belongs here.
 */
final class Memory
{
    /** @var array<string, mixed> */
    private array $items = [];

    public function get(string $key): mixed
    {
        return $this->items[$key] ?? null;
    }

    public function put(string $key, mixed $value): void
    {
        $this->items[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($this->items[$key]);
    }
}
