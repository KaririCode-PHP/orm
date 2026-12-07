<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Support;

use KaririCode\Contract\DI\BindableContainer;

// ── ArrayContainer ───────────────────────────────────────────────────

/** The smallest BindableContainer: closures or instances by id, singletons built once. */
final class ArrayContainer implements BindableContainer
{
    /** @var array<string, array{callable|string|null, bool}> */
    private array $bindings = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    #[\Override]
    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }
        [$concrete, $singleton] = $this->bindings[$id] ?? throw new \OutOfBoundsException("unknown service {$id}");
        $service = is_callable($concrete) ? $concrete() : $concrete;
        if ($singleton) {
            $this->instances[$id] = $service;
        }

        return $service;
    }

    #[\Override]
    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances) || array_key_exists($id, $this->bindings);
    }

    #[\Override]
    public function bind(string $abstract, callable|string|null $concrete, bool $singleton = false): void
    {
        unset($this->instances[$abstract]);
        $this->bindings[$abstract] = [$concrete, $singleton];
    }

    #[\Override]
    public function instance(string $abstract, mixed $value): void
    {
        $this->instances[$abstract] = $value;
    }
}
