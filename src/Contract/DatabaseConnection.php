<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\ORM\Query\SqlFragment;

// ── DatabaseConnection ───────────────────────────────────────────────

/**
 * Statement execution, transaction and tenancy primitives consumed by every
 * persistence service (UnitOfWork, repositories, relation loader, schema
 * tooling, outbox, bulk operator).
 *
 * Services depend on this contract instead of the concrete PDO wrapper so
 * that the wrapper can stay final and test doubles can be created without
 * bypassing finality (ADR-013).
 *
 * Named DatabaseConnection rather than Connection because the Contract\Connection
 * namespace already hosts TenantStrategy and because the concrete class keeps
 * the short name Connection for bootstrap code.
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
