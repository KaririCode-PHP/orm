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
 * Example: `$storage->find(TenantScope::class)?->tenantId`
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
