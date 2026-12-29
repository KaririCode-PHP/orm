<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection\Strategy;

use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── PostgreSqlTenantStrategy ─────────────────────────────────────────

/**
 * PostgreSQL tenancy by row-level security, advisory locks by
 * pg_advisory_xact_lock().
 *
 * activate() runs `set_config('app.current_tenant', :tid, true)`: the
 * setting is transaction-local, so it never outlives the transaction on a
 * pooled connection, and Connection re-applies it at each outermost
 * BEGIN. The policies filter every query of the transaction, raw SQL
 * included; repositories add their own tenant predicate as well.
 * Locks are transaction-scoped and PostgreSQL releases them itself.
 *
 * Preconditions: tenant-scoped tables have RLS enabled (FORCE for the table
 * owner) with policies on current_setting('app.current_tenant', true); the
 * application connects as a role the policies apply to. Locks are taken
 * inside a transaction.
 *
 * Thread-safety: stateless.
 *
 * Side effects: set_config() and advisory-lock statements.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Strategy\PostgreSqlTenantStrategy;
 *
 * $strategy = new PostgreSqlTenantStrategy();
 *
 * // Row-level security filters in the database, so no WHERE predicate is added. The policy:
 * // CREATE POLICY tenant ON invoices USING (tenant_id = current_setting('app.current_tenant', true));
 * assert($strategy->tenantWhereFragment('acme') === null);
 * assert($strategy->requiresTransactionForActivation());
 * ```
 *
 * References: ADR-006, ADR-007; SPEC-001 §6.2; PostgreSQL 16, Row Security Policies.
 *
 * @api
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
