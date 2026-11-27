<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Entity ───────────────────────────────────────────────────────────

/**
 * Marks a class as an ORM-managed entity mapped to a database table.
 *
 * The ORM discovers entities exclusively via this attribute — no XML,
 * no YAML, no separate mapping files (ADR-ORM-001 §2.1).
 *
 * Multi-tenancy: when rlsEnabled is true, the TenantConnectionFactory
 * injects SET LOCAL rls.tenant_id = :id before every query on this table.
 * The PostgreSQL RLS policy must exist on the table independently.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Entity
{
    public function __construct(
        public readonly string $table,
        public readonly string $schema = 'public',
        public readonly bool $rlsEnabled = false,
        public readonly bool $readOnly = false,
    ) {}
}
