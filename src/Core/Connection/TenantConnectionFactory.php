<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection;

use KaririCode\ORM\Exception\MissingTenantContextException;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Exception\TenancyException;
use KaririCode\ORM\Core\Tenancy\TenantContext;

// ── TenantConnectionFactory ──────────────────────────────────────────

/**
 * Runs repository reads under the active tenant: fails closed for
 * tenant-scoped entities when no tenant is set, and owns the transaction
 * the read needs.
 *
 * withTenantTransaction() opens a transaction unless one is active, sets
 * the tenant on the connection when rlsRequired, runs the operation and
 * commits or rolls back what it opened; inside a caller's transaction it
 * only joins it (no savepoint). openStreamTransaction() serves a generator:
 * it opens a transaction only when rlsRequired, a savepoint inside a
 * caller's transaction, and leaves commit or rollback to the caller.
 * tenantWhereFragment() gives the strategy's predicate for the active
 * tenant, or null.
 *
 * Preconditions: rlsRequired is the entity's #[Entity(rlsEnabled)]; without
 * an active tenant it throws TenancyException before any SQL runs.
 *
 * Thread-safety: holds no state of its own; the tenant lives in
 * TenantContext, the transaction in the connection.
 *
 * Side effects: transactions and tenant activation on the connection.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DatabaseConnection;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 * use KaririCode\ORM\Exception\MissingTenantContextException;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $tenant = new TenantContext();
 * $factory = new TenantConnectionFactory($db, $tenant);
 * $count = fn (): mixed => $factory->withTenantTransaction(
 *     rlsRequired: true,
 *     operation: fn (DatabaseConnection $c): mixed => $c->fetchOne('SELECT 1 AS n'),
 * );
 *
 * try {
 *     $count();
 * } catch (MissingTenantContextException $refused) {
 * }
 * assert(isset($refused));
 *
 * $tenant->set('acme');
 * assert($count() === ['n' => 1]);
 * ```
 *
 * References: ADR-007; SPEC-001 §6.2.
 *
 * @api
 */
final class TenantConnectionFactory
{
    public function __construct(
        private readonly DatabaseConnection   $connection,
        public readonly TenantContext $context,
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
            throw MissingTenantContextException::beforeRls();
        }

        return $this->connection;
    }

    /**
     * The connection, ready for a streaming cursor. When rlsRequired, it opens a
     * transaction first (a savepoint inside a caller's one) and activates the
     * tenant; otherwise it opens none.
     *
     * Unlike withTenantTransaction(), this method returns immediately after
     * TX setup — the caller is responsible for commit/rollback. This is
     * necessary because generators cannot be returned from callable wrappers.
     *
     * Usage: call in stream(), wrap the generator loop in try/finally, and
     * call commitStreamTransaction() on success or rollBackStreamTransaction() on exception,
     * both only when rlsRequired.
     *
     * @throws TenancyException when rlsRequired is true and no tenant is active
     */
    public function openStreamTransaction(bool $rlsRequired): DatabaseConnection
    {
        if ($rlsRequired) {
            $tenantId = $this->context->current();
            if ($tenantId === null) {
                throw MissingTenantContextException::beforeRls();
            }
            $this->connection->beginTransaction();
            try {
                $this->connection->setTenantId($tenantId);
            } catch (\Throwable $failure) {
                $this->connection->rollBack();
                throw $failure;
            }
        }

        return $this->connection;
    }

    /**
     * Commits the stream transaction opened by openStreamTransaction().
     * No-op when no transaction is active. Inside one that the stream did not
     * open it would commit the caller's.
     */
    public function commitStreamTransaction(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->commit();
        }
    }

    /**
     * Rolls back the stream transaction opened by openStreamTransaction().
     * No-op when no transaction is active. Inside one that the stream did not
     * open it would roll back the caller's.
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
     * - Opens a transaction unless one is active; inside the caller's it only joins it.
     * - Sets the tenant on the connection if rlsRequired is true.
     * - Commits the transaction it opened on success.
     * - Rolls back the transaction it opened on exception, then rethrows.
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
                throw MissingTenantContextException::beforeRls();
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
     * For SQL of your own on databases without native RLS (MySQL): the
     * repositories and the relation loader add a predicate themselves. The
     * strategy contract guarantees a bound parameter, never an interpolated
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
