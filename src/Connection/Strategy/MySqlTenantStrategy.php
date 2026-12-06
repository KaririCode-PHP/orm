<?php

declare(strict_types=1);

namespace KaririCode\ORM\Connection\Strategy;

use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Query\SqlFragment;

// ── MySqlTenantStrategy ──────────────────────────────────────────────

/**
 * MySQL/MariaDB tenant isolation via WHERE clause injection and GET_LOCK().
 *
 * MySQL does not have PostgreSQL-style Row Level Security. Tenant isolation is
 * enforced at the application level by injecting a WHERE tenant_id = :tid
 * clause into every repository query. AbstractRepository calls
 * TenantStrategy::tenantWhereFragment() and appends the parameterized
 * fragment to the QueryBuilder when the return value is non-null.
 *
 * Advisory locks: MySQL's GET_LOCK(name, timeout) provides named SESSION-scoped
 * locks, unlike PostgreSQL's transaction-scoped pg_advisory_xact_lock. To give
 * both databases the same semantics, this strategy records every lock it
 * acquires and Connection releases them (RELEASE_LOCK) when the outermost
 * transaction commits or rolls back. Without this, long-running workers
 * (Swoole, RoadRunner, FrankenPHP) would leak locks across requests.
 *
 * ADR-ORM-007 §6: MySQL tenancy uses query-level isolation, not server-side RLS.
 * Schema-level isolation (separate schemas per tenant) is an alternative not
 * covered by this strategy.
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
        return $this->getLock($connection, $lockKey, $this->lockTimeoutSeconds);
    }

    #[\Override]
    public function tryAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        return $this->getLock($connection, $lockKey, 0);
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
            throw QueryDefinitionException::invalidIdentifier();
        }

        return SqlFragment::of("{$tenantColumn} = :__tenant_id", ['__tenant_id' => $tenantId]);
    }

    // ── Private ──────────────────────────────────────────────────────────

    private function getLock(DatabaseConnection $connection, int $lockKey, int $timeoutSeconds): bool
    {
        $lockName = "orm_advisory_{$lockKey}";
        $row      = $connection->fetchOne(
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
