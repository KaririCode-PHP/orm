<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Tenancy;

use KaririCode\Contract\Context\ContextStorage;

// ── InMemoryContextStorage ───────────────────────────────────────────

/**
 * ContextStorage for one request per process (PHP-FPM): typed slots in an
 * array on the instance, never in static state.
 *
 * store() keys a slot by the type the caller names, not the value's class;
 * find() returns the value only when it is an instance of that type.
 * Long-running runtimes inject their fiber or coroutine storage instead
 * (kariricode/runtime).
 *
 * Preconditions: one instance per request.
 *
 * Thread-safety: not shared across fibers or coroutines by design.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Tenancy\InMemoryContextStorage;
 * use KaririCode\ORM\Core\Tenancy\TenantScope;
 *
 * $storage = new InMemoryContextStorage();
 * $storage->store(TenantScope::class, new TenantScope('acme'));
 *
 * assert($storage->find(TenantScope::class)?->tenantId === 'acme');
 *
 * $storage->clear();
 * assert($storage->find(TenantScope::class) === null);
 * ```
 *
 * References: Spec V4.3.3 §12; kariricode/contract 2.11.
 *
 * @since 4.7.0
 *
 * @api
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
     * The signature published in kariricode/contract 2.11.0: the slot is keyed
     * by the type the caller names, not by the value's concrete class.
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
