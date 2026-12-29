<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Tenancy;

// ── TenantScope ──────────────────────────────────────────────────────

/**
 * The context slot that holds the active tenant id, or null for none.
 *
 * Kept in a Contract\Context\ContextStorage, so each request, fiber or
 * coroutine sees its own tenant.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Tenancy\InMemoryContextStorage;
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 * use KaririCode\ORM\Core\Tenancy\TenantScope;
 *
 * $storage = new InMemoryContextStorage();
 * (new TenantContext($storage))->set('acme');
 *
 * assert($storage->find(TenantScope::class)?->tenantId === 'acme');
 * ```
 *
 * References: Spec V4.3.3 §12; kariricode/contract 2.11 §8.5.
 *
 * @since 4.7.0
 *
 * @api
 */
final readonly class TenantScope
{
    public function __construct(public ?string $tenantId) {}
}
