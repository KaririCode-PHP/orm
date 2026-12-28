<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\ORM\Core\Query\SqlFragment;

// ── DatabaseConnection ───────────────────────────────────────────────

/**
 * Statement execution, transactions, tenancy and advisory locks, as every
 * persistence service sees them: UnitOfWork, repositories, RelationLoader,
 * schema tools, OutboxWriter and BulkOperator.
 *
 * Services depend on this port instead of the PDO wrapper, so Connection
 * stays final and tests can supply doubles. The name avoids a clash with
 * the Contract\Connection namespace and leaves Connection to bootstrap code.
 *
 * Preconditions: bindings are named (key => value) or positional (0-based
 * list); beginTransaction() nests, and commit() or rollBack() without an
 * open transaction throws TransactionException. In a transaction that the
 * database gave up, every statement and the commit() fail until its
 * rollBack() (ADR-026).
 *
 * Thread-safety: an implementation holds per-connection state (transaction
 * depth, active tenant): one per worker or coroutine.
 *
 * Side effects: database I/O.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 *
 * $connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $connection->execute('CREATE TABLE carts (id INTEGER, expires_at TEXT)');
 * $connection->execute("INSERT INTO carts VALUES (1, '2026-01-01'), (2, '2027-01-01')");
 *
 * $sql = 'DELETE FROM carts WHERE expires_at < :now';
 * $removed = $connection->execute($sql, ['now' => '2026-12-06']);
 *
 * assert($removed === 1 && $connection->fetchOne('SELECT id FROM carts') === ['id' => 2]);
 * ```
 *
 * References: ADR-013, ADR-026; SPEC-001 §6.1.
 *
 * @api
 */
interface DatabaseConnection
{
    /**
     * Verifies the connection is live and reconnects when it is not.
     * Must not be called inside an active transaction.
     */
    public function ensureConnected(): void;

    /**
     * @param array<int|string, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $bindings = []): array;

    /**
     * @param array<int|string, mixed> $bindings
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $bindings = []): ?array;

    /**
     * Streams rows one at a time without buffering the full result set.
     *
     * @param array<int|string, mixed> $bindings
     * @return \Generator<int, array<string, mixed>>
     */
    public function fetchGenerator(string $sql, array $bindings = []): \Generator;

    /**
     * Executes a data-modifying statement.
     *
     * @param array<int|string, mixed> $bindings
     * @return int Number of rows affected by the statement.
     */
    public function execute(string $sql, array $bindings = []): int;

    public function lastInsertId(?string $sequence = null): string;

    /** Opens a transaction, or a savepoint when one is already active. */
    public function beginTransaction(): void;

    public function commit(): void;

    public function rollBack(): void;

    public function inTransaction(): bool;

    /**
     * Runs $callback once the outermost transaction commits: at once when no
     * transaction is open, never when it rolls back. A callback registered
     * inside a savepoint that rolls back is dropped with it. Callbacks run in
     * registration order after the COMMIT; each runs even when an earlier one
     * throws, and the first exception is rethrown after the last.
     *
     * @param \Closure(): void $callback
     */
    public function afterCommit(\Closure $callback): void;

    /** PDO driver name: pgsql, mysql, sqlite, … */
    public function driverName(): string;

    /**
     * Makes $tenantId the active tenant of this connection. Transaction-scoped
     * strategies (PostgreSQL RLS) re-activate it at the start of every outermost
     * transaction, so reads AND UnitOfWork writes run under the tenant.
     */
    public function setTenantId(string $tenantId): void;

    /** Forgets the active tenant (end of request in long-running workers). */
    public function clearTenant(): void;

    /**
     * Parameterized tenant predicate for strategies that enforce isolation in
     * the application (MySQL, SQLite), or null when the database enforces it
     * server-side (PostgreSQL RLS) or tenancy is disabled.
     */
    public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): ?SqlFragment;

    /** Blocks until the advisory lock is acquired. */
    public function acquireAdvisoryLock(int $lockKey): void;

    /** Returns false immediately when the advisory lock is held elsewhere. */
    public function tryAdvisoryLock(int $lockKey): bool;

    public function ping(): bool;

    public function reconnect(): void;
}
