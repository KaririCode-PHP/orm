<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tenancy;

use KaririCode\Contract\Context\ContextStorage;

// ── InMemoryContextStorage ───────────────────────────────────────────

/**
 * Default ContextStorage for one request per process (PHP-FPM). Long-running
 * runtimes inject their coroutine/fiber storage instead (kariricode/runtime).
 * State is per instance, never static (Spec V4.3.3 §12).
 *
 * Thread-safety: not shared across fibers or coroutines by design.
 *
 * @since 4.7.0
 */
final class InMemoryContextStorage implements ContextStorage
{
    /** @var array<class-string, object> */
    private array $slots = [];

    #[\Override]
    public function find(string $type): ?object
    {
        $value = $this->slots[$type] ?? null;

        return $value instanceof $type ? $value : null;
    }

    /**
     * Assinatura publicada no kariricode/contract 2.11.0: o slot e chaveado
     * pelo tipo nomeado pelo chamador, nao pela classe concreta do valor.
     */
    #[\Override]
    public function store(string $type, object $value): void
    {
        $this->slots[$type] = $value;
    }

    #[\Override]
    public function clear(): void
    {
        $this->slots = [];
    }
}
