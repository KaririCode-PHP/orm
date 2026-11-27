<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tenancy;

// ── TenantScope ──────────────────────────────────────────────────────

/**
 * Context slot holding the active tenant (null = none). Stored in a
 * Contract\Context\ContextStorage so each request, fiber or coroutine sees
 * its own tenant (Spec V4.3.3 §12; contract 2.11 §8.5 "tenancy").
 *
 * @since 4.7.0
 */
final readonly class TenantScope
{
    public function __construct(public ?string $tenantId) {}
}
