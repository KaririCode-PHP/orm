<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract\Connection;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── TenantStrategy ───────────────────────────────────────────────────

/**
 * Database-specific tenancy and advisory locking, plugged into Connection:
 * how a tenant is activated, how reads are filtered and how locks work.
 *
 * PostgreSQL activates a transaction-local setting that RLS policies read;
 * MySQL activates nothing and returns a WHERE predicate that
 * AbstractRepository adds to reads of tenant-scoped entities; the Null
 * strategy does neither. Connection calls activate() at setTenantId() or
 * at the next outermost BEGIN when requiresTransactionForActivation(), and
 * releaseAdvisoryLocks() at the outermost COMMIT or ROLLBACK.
 *
 * Preconditions: tenantWhereFragment() binds the tenant id, never
 * interpolates it, and validates the column name. acquireAdvisoryLock()
 * returns false when the lock was not obtained.
 *
 * Thread-safety: an implementation may hold the locks it took (MySQL), so
 * use one instance per connection.
 *
 * Side effects: SQL on the connection it is given.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
 *
 * $connection = new Connection(
 *     new ConnectionConfig(dsn: 'sqlite::memory:', username: '', password: ''),
 *     tenantStrategy: new MySqlTenantStrategy(),
 * );
 * $where = $connection->tenantWhereFragment('acme');
 *
 * assert($where?->sql === 'tenant_id = :__tenant_id');
 * assert($where->bindings === ['__tenant_id' => 'acme']);
 * ```
 *
 * References: ADR-006, ADR-007; SPEC-001 §6.2.
 *
 * @api
 */
interface TenantStrategy
{
    /**
     * Activates tenant isolation for subsequent queries on this connection.
     *
     * Called inside an active transaction for databases that require it
     * (e.g. PostgreSQL's transaction-local set_config).
     */
    public function activate(DatabaseConnection $connection, string $tenantId): void;

    /**
     * Acquires an exclusive advisory lock identified by $lockKey.
     *
     * Blocks until the lock is available. Must be called inside a transaction.
     * Returns true on success; implementations that do not support advisory
     * locks should return true without side effects.
     */
    public function acquireAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool;

    /**
     * Attempts a non-blocking advisory lock acquisition.
     *
     * Returns false immediately if the lock is held by another session.
     * Implementations without advisory lock support should return true.
     */
    public function tryAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool;

    /**
     * Releases every advisory lock this strategy acquired on the connection.
     *
     * Called by the connection when the outermost transaction commits or rolls
     * back, so advisory locks are transaction-scoped on every database.
     * Strategies whose locks are already transaction-scoped (PostgreSQL
     * pg_advisory_xact_lock) implement this as a no-op.
     */
    public function releaseAdvisoryLocks(DatabaseConnection $connection): void;

    /**
     * Returns whether this strategy requires an active transaction before
     * tenant activation (true for PostgreSQL set_config, false for WHERE-based).
     */
    public function requiresTransactionForActivation(): bool;

    /**
     * Parameterized WHERE predicate enforcing tenant isolation at query level,
     * or null when the database enforces isolation server-side (PostgreSQL RLS)
     * or tenancy is disabled.
     *
     * Implementations MUST bind the tenant identifier as a parameter — never
     * interpolate it. Escaping by doubling quotes is not safe on MySQL with
     * backslash escapes enabled (the default sql_mode).
     *
     * Example (MySQL): SqlFragment("tenant_id = :__tenant_id", ['__tenant_id' => 'abc'])
     */
    public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): ?SqlFragment;
}
