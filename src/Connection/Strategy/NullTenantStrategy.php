<?php

declare(strict_types=1);

namespace KaririCode\ORM\Connection\Strategy;

use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Query\SqlFragment;

// ── NullTenantStrategy ───────────────────────────────────────────────

/**
 * No-op tenant strategy for single-tenant applications and test environments.
 *
 * Use when:
 * - The application is single-tenant and no RLS or tenant isolation is needed.
 * - Integration tests run against SQLite or an isolated PostgreSQL schema where
 *   setting up RLS policies would add unnecessary complexity.
 * - A database does not support the PostgreSQL RLS mechanism.
 *
 * All methods are safe no-ops. acquireAdvisoryLock/tryAdvisoryLock return true
 * without issuing any SQL, so callers that rely on lock semantics should note
 * that concurrent access is NOT serialised when using this strategy.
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
