<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection\Strategy;

use KaririCode\ORM\Exception\InvalidIdentifierException;
use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── MySqlTenantStrategy ──────────────────────────────────────────────

/**
 * MySQL and MariaDB tenancy: isolation by a bound WHERE predicate on the
 * tenant column, advisory locks by GET_LOCK().
 *
 * MySQL has no RLS: activate() does nothing, and AbstractRepository appends
 * tenantWhereFragment() (`tenant_id = :__tenant_id`) to every read of a
 * tenant-scoped entity (#[Entity(rlsEnabled: true)]), find() by id
 * included. GET_LOCK locks are session-scoped, so the strategy records the
 * names it takes (orm_advisory_{key}) and Connection releases them at the
 * outermost COMMIT or ROLLBACK, the same lifetime as PostgreSQL's.
 *
 * Preconditions: tenant-scoped tables have the tenant column; inserts set
 * it to the current tenant. Scoped repositories reject raw SQL. Independent
 * read models must supply their own predicates. A lock taken outside a
 * transaction is held until the next one ends.
 *
 * Thread-safety: holds the names of its locks: one instance per
 * connection.
 *
 * Side effects: GET_LOCK and RELEASE_LOCK statements.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
 *
 * $strategy = new MySqlTenantStrategy(lockTimeoutSeconds: 2);
 * $where = $strategy->tenantWhereFragment('acme', 'account_id');
 *
 * assert($where->sql === 'account_id = :__tenant_id');
 * assert($where->bindings === ['__tenant_id' => 'acme']);
 * ```
 *
 * References: ADR-006, ADR-007; SPEC-001 §6.2.
 *
 * @api
 */
final class MySqlTenantStrategy implements TenantStrategy
{
    /** @var array<string, true> Lock names held by this session, released at transaction end. */
    private array $heldLocks = [];

    public function __construct(
        /** Lock acquisition timeout in seconds. 0 = non-blocking. */
        private readonly int $lockTimeoutSeconds = 5,
    ) {}

    #[\Override]
    public function activate(DatabaseConnection $connection, string $tenantId): void
    {
        // MySQL has no server-side RLS parameter. Activation is a no-op here;
        // isolation is enforced via tenantWhereFragment() in repository queries.
    }

    #[\Override]
    public function acquireAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        return $this->getLock(connection: $connection, lockKey: $lockKey, timeoutSeconds: $this->lockTimeoutSeconds);
    }

    #[\Override]
    public function tryAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        return $this->getLock(connection: $connection, lockKey: $lockKey, timeoutSeconds: 0);
    }

    #[\Override]
    public function releaseAdvisoryLocks(DatabaseConnection $connection): void
    {
        foreach (array_keys($this->heldLocks) as $lockName) {
            $connection->fetchOne('SELECT RELEASE_LOCK(:name) AS released', ['name' => $lockName]);
        }
        $this->heldLocks = [];
    }

    #[\Override]
    public function requiresTransactionForActivation(): bool
    {
        return false;
    }

    #[\Override]
    public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): SqlFragment
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tenantColumn) !== 1) {
            throw InvalidIdentifierException::given();
        }

        return SqlFragment::of("{$tenantColumn} = :__tenant_id", ['__tenant_id' => $tenantId]);
    }

    // ── Private ──────────────────────────────────────────────────────────

    private function getLock(DatabaseConnection $connection, int $lockKey, int $timeoutSeconds): bool
    {
        $lockName = "orm_advisory_{$lockKey}";
        // GET_LOCK is reentrant and requires a matching release per acquisition.
        if (isset($this->heldLocks[$lockName])) {
            return true;
        }
        $row = $connection->fetchOne(
            'SELECT GET_LOCK(:name, :timeout) AS acquired',
            ['name' => $lockName, 'timeout' => $timeoutSeconds],
        );
        $acquired = filter_var($row['acquired'] ?? null, FILTER_VALIDATE_INT) === 1;

        if ($acquired) {
            $this->heldLocks[$lockName] = true;
        }

        return $acquired;
    }
}
