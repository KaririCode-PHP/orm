<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection\Strategy;

use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── NullTenantStrategy ───────────────────────────────────────────────

/**
 * Tenancy and locking turned off: no tenant activation, no predicate, and
 * advisory locks that are granted without taking anything.
 *
 * The default for SQLite and any driver other than pgsql and mysql.
 * Callers that rely on advisory locks get no mutual exclusion from it.
 *
 * Preconditions: single-tenant data, or isolation handled outside the ORM.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Connection\Strategy\NullTenantStrategy;
 *
 * $connection = new Connection(
 *     new ConnectionConfig('sqlite::memory:', '', ''),
 *     tenantStrategy: new NullTenantStrategy(),
 * );
 *
 * assert($connection->tenantWhereFragment('acme') === null);   // no predicate is added
 * ```
 *
 * References: ADR-007; SPEC-001 §6.2.
 *
 * @api
 */
final class NullTenantStrategy implements TenantStrategy
{
    #[\Override]
    public function activate(DatabaseConnection $connection, string $tenantId): void
    {
        // No-op: single-tenant mode requires no activation
    }

    #[\Override]
    public function acquireAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        // No-op: advisory locks are not available; return true to allow callers to proceed.
        // Concurrent access is NOT serialised — use PostgreSqlTenantStrategy in production.
        return true;
    }

    #[\Override]
    public function tryAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        return true;
    }

    #[\Override]
    public function releaseAdvisoryLocks(DatabaseConnection $connection): void {}

    #[\Override]
    public function requiresTransactionForActivation(): bool
    {
        return false;
    }

    #[\Override]
    public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): ?SqlFragment
    {
        return null;
    }
}
