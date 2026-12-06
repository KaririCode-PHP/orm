<?php

declare(strict_types=1);

namespace KaririCode\ORM\Connection;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Query\SqlFragment;
use KaririCode\ORM\Exception\TenancyException;
use KaririCode\ORM\Tenancy\TenantContext;

// ── TenantConnectionFactory ──────────────────────────────────────────

/**
 * Returns a Connection with the PostgreSQL RLS tenant variable activated.
 *
 * RLS isolation requires the parameter app.current_tenant to be set before
 * every query on a tenant-scoped table. Because set_config(..., true) is
 * transaction-local, all RLS operations must run inside a transaction.
 *
 * Protocol for RLS-enabled entities:
 *   1. withTenantTransaction(rlsRequired: true) throws if no tenant is active.
 *   2. A transaction is opened (or the existing one is joined via savepoint).
 *   3. set_config('app.current_tenant', :id, true) is issued inside the TX.
 *   4. The operation callable executes.
 *   5. This factory commits/rolls back the transaction it opened.
 *      If the caller already owns a transaction, we join it via savepoints
 *      and do not commit the outer TX.
 *
 * Non-RLS entities skip tenant variable setup — the connection is returned as-is.
 *
 * ADR-ORM-007 §4: get() no longer opens transactions. All TX management is
 * consolidated in withTenantTransaction() to avoid ownership ambiguity.
 */
final class TenantConnectionFactory
{
    public function __construct(
        private readonly DatabaseConnection   $connection,
        private readonly TenantContext $context,
    ) {}

    /**
     * Returns a connection ready for querying, optionally with RLS set up.
     *
     * Does NOT open a transaction — use withTenantTransaction() for that.
     *
     * @throws TenancyException when rlsRequired is true and no tenant is active
     */
    public function get(bool $rlsRequired = false): DatabaseConnection
    {
        if ($rlsRequired && $this->context->current() === null) {
            throw TenancyException::missingTenantContext();
        }

        return $this->connection;
    }

    /**
     * Opens a transaction, activates the tenant variable if required, and
     * returns the connection ready for a streaming cursor.
     *
     * Unlike withTenantTransaction(), this method returns immediately after
     * TX setup — the caller is responsible for commit/rollback. This is
     * necessary because generators cannot be returned from callable wrappers.
     *
     * Usage: call in stream(), wrap the generator loop in try/finally, and
     * call commitStreamConnection() on success or rollback on exception.
     *
     * @throws TenancyException when rlsRequired is true and no tenant is active
     */
    public function openStreamTransaction(bool $rlsRequired): DatabaseConnection
    {
        if ($rlsRequired) {
            $tenantId = $this->context->current();
            if ($tenantId === null) {
                throw TenancyException::missingTenantContext();
            }
            $this->connection->beginTransaction();
            $this->connection->setTenantId($tenantId);
        }

        return $this->connection;
    }

    /**
     * Commits the stream transaction opened by openStreamTransaction().
     * No-op when no transaction is active (non-RLS entities).
     */
    public function commitStreamTransaction(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->commit();
        }
    }

    /**
     * Rolls back the stream transaction opened by openStreamTransaction().
     * No-op when no transaction is active.
     */
    public function rollBackStreamTransaction(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->rollBack();
        }
    }

    /**
     * Wraps a callable in a transaction with the optional tenant variable set.
     *
     * - Opens a transaction (or savepoint if already in one).
     * - Sets app.current_tenant if rlsRequired is true.
     * - Commits (or releases savepoint) on success.
     * - Rolls back (or rolls back to savepoint) on exception.
     *
     * @template T
     * @param callable(DatabaseConnection): T $operation
     * @return T
     */
    public function withTenantTransaction(bool $rlsRequired, callable $operation): mixed
    {
        $conn            = $this->connection;
        $ownedTransaction = !$conn->inTransaction();
        $tenantId         = null;

        if ($rlsRequired) {
            $tenantId = $this->context->current();
            if ($tenantId === null) {
                throw TenancyException::missingTenantContext();
            }
        }

        if ($ownedTransaction) {
            $conn->beginTransaction();
        }

        try {
            // set_config(..., true) is transaction-local — must be inside TX
            if ($tenantId !== null) {
                $conn->setTenantId($tenantId);
            }

            $result = $operation($conn);

            if ($ownedTransaction) {
                $conn->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($ownedTransaction && $conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Parameterized tenant predicate for WHERE-based isolation, or null when
     * no tenant is active or the database enforces isolation server-side
     * (PostgreSQL RLS).
     *
     * Used by AbstractRepository::buildQuery() to inject tenant isolation into
     * SELECT queries for databases without native RLS (MySQL, SQLite). The
     * strategy contract guarantees a bound parameter — never an interpolated
     * literal.
     */
    public function tenantWhereFragment(string $tenantColumn = 'tenant_id'): ?SqlFragment
    {
        $tenantId = $this->context->current();

        if ($tenantId === null) {
            return null;
        }

        return $this->connection->tenantWhereFragment($tenantId, $tenantColumn);
    }
}
