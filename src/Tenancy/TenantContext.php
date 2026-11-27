<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tenancy;

use KaririCode\Contract\Context\ContextStorage;
use KaririCode\ORM\Exception\TenancyException;

// ── TenantContext ────────────────────────────────────────────────────

/**
 * Per-request tenant identifier carrier.
 *
 * In FPM this is a singleton — one request, one tenant, one instance.
 * In Swoole/RoadRunner each coroutine/fiber should carry its own instance
 * injected via DI scoping — never share across request boundaries.
 *
 * The context is set by middleware before any ORM call and cleared via
 * clear() at the end of the request cycle (resetForRequest pattern).
 */
final class TenantContext
{
    public function __construct(
        private readonly ContextStorage $storage = new InMemoryContextStorage(),
    ) {}

    public function set(string $tenantId): void
    {
        $this->storage->store(TenantScope::class, new TenantScope($tenantId));
    }

    public function current(): ?string
    {
        return $this->storage->find(TenantScope::class)?->tenantId;
    }

    public function require(): string
    {
        return $this->current() ?? throw TenancyException::missingTenantContext();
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
