<?php

declare(strict_types=1);

namespace KaririCode\ORM\Connection\Strategy;

use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Query\SqlFragment;

// ── PostgreSqlTenantStrategy ─────────────────────────────────────────

/**
 * PostgreSQL tenant isolation via transaction-local custom parameter + advisory locks.
 *
 * Tenant activation: set_config('app.current_tenant', :id, true)
 *   - The boolean `true` flag makes the change transaction-local: it reverts
 *     automatically at COMMIT/ROLLBACK, preventing tenant bleed across
 *     connection-pool reuse (ADR-ORM-007 §3).
 *   - Must be called inside an active transaction.
 *   - All RLS policies on tenant-scoped tables must reference current_setting(
 *     'app.current_tenant', true) in their USING/WITH CHECK clauses.
 *
 * Advisory locks: pg_advisory_xact_lock() serialises per-aggregate writes
 *   without SELECT … FOR UPDATE on the entity row. Locks release automatically
 *   at COMMIT/ROLLBACK — no explicit release needed (ADR-ORM-006 §2).
 *
 * tenantWhereFragment() returns null because RLS enforces isolation server-side;
 * no additional WHERE is needed in application queries.
 */
final class PostgreSqlTenantStrategy implements TenantStrategy
{
    #[\Override]
    public function activate(DatabaseConnection $connection, string $tenantId): void
    {
        $connection->execute(
            "SELECT set_config('app.current_tenant', :tid, true)",
            ['tid' => $tenantId],
        );
    }

    #[\Override]
    public function acquireAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        $connection->execute(
            'SELECT pg_advisory_xact_lock(:key)',
            ['key' => $lockKey],
        );
        return true;
    }

    #[\Override]
    public function tryAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        $row = $connection->fetchOne(
            'SELECT pg_try_advisory_xact_lock(:key) AS acquired',
            ['key' => $lockKey],
        );
        return (bool) ($row['acquired'] ?? false);
    }

    #[\Override]
    public function releaseAdvisoryLocks(DatabaseConnection $connection): void
    {
        // pg_advisory_xact_lock is transaction-scoped: PostgreSQL releases it
        // at COMMIT/ROLLBACK. Nothing to do.
    }

    #[\Override]
    public function requiresTransactionForActivation(): bool
    {
        return true;
    }

    #[\Override]
    public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): ?SqlFragment
    {
        // RLS enforces isolation transparently — no WHERE injection needed.
        return null;
    }
}
