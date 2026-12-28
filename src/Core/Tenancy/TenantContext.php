<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Tenancy;

use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Exception\MissingTenantContextException;
use KaririCode\Contract\Context\ContextStorage;

// ── TenantContext ────────────────────────────────────────────────────

/**
 * The active tenant of a request, kept as a TenantScope slot in a
 * ContextStorage.
 *
 * set() and clear() change only the tenant slot; current() returns the id
 * or null, and require() throws MissingTenantContextException when none is set.
 * Session::setTenant() calls set() and also sets the tenant on the
 * connection.
 *
 * Preconditions: middleware sets the tenant before the first ORM call and
 * clears it at the end of the request (Session::resetForRequest()).
 *
 * Thread-safety: as safe as its storage: inject the runtime's fiber or
 * coroutine storage in Swoole or RoadRunner.
 *
 * Side effects: writes its storage slot.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 *
 * $context = new TenantContext();
 * $context->set('acme');
 *
 * assert($context->require() === 'acme' && $context->isActive());
 *
 * $context->clear();   // at the end of the request
 * assert($context->current() === null);
 * ```
 *
 * References: ADR-007; Spec V4.3.3 §12.
 *
 * @api
 */
final class TenantContext
{
    public function __construct(
        private readonly ContextStorage $storage = new InMemoryContextStorage(),
    ) {}

    public function set(string $tenantId): void
    {
        if (trim($tenantId) === '') {
            throw TenantBoundaryException::emptyTenant();
        }
        if ($this->current() !== null && $this->current() !== $tenantId) {
            throw TenantBoundaryException::switchWithinContext();
        }
        $this->storage->store(TenantScope::class, new TenantScope($tenantId));
    }

    public function current(): ?string
    {
        return $this->storage->find(TenantScope::class)?->tenantId;
    }

    public function require(): string
    {
        return $this->current() ?? throw MissingTenantContextException::beforeRls();
    }

    /** Clears only the tenant slot; other context (trace, identity) is untouched. */
    public function clear(): void
    {
        $this->storage->store(TenantScope::class, new TenantScope(null));
    }

    public function isActive(): bool
    {
        return $this->current() !== null;
    }
}
