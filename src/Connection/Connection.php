<?php

declare(strict_types=1);

namespace KaririCode\ORM\Connection;

use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\ORM\Connection\Strategy\MySqlTenantStrategy;
use KaririCode\ORM\Connection\Strategy\NullTenantStrategy;
use KaririCode\ORM\Connection\Strategy\PostgreSqlTenantStrategy;
use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\QueryLogger;
use KaririCode\ORM\Exception\ConnectionException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\TenancyException;
use KaririCode\ORM\Exception\TransactionException;
use KaririCode\ORM\Query\SqlFragment;

// ── Connection ───────────────────────────────────────────────────────

/**
 * Thin, zero-dependency wrapper around a single PDO connection.
 *
 * Responsibility is intentionally narrow: statement execution, nested
 * transaction primitives (via savepoints), tenant variable injection,
 * and advisory lock management. All query building happens upstream in
 * QueryBuilder / UnitOfWork.
 *
 * Tenant isolation and advisory locks are delegated to TenantStrategy,
 * which provides database-specific implementations (PostgreSQL RLS, MySQL
 * GET_LOCK, or a no-op for single-tenant deployments).
 *
 * When no TenantStrategy is given, one is chosen from the PDO driver:
 * pgsql → PostgreSqlTenantStrategy, mysql → MySqlTenantStrategy, anything
 * else (sqlite, …) → NullTenantStrategy. Previously PostgreSQL was assumed for
 * every driver, which issued set_config() calls against MySQL/SQLite.
 *
 * ADR-ORM-007 §3–5: Transaction-local tenant activation; strategy-based isolation.
 * ADR-ORM-006 §2: Advisory lock semantics.
 */
final class Connection implements DatabaseConnection
{
    private \PDO $pdo;
    private int $transactionDepth = 0;
    private ?string $activeTenantId = null;
    private readonly TenantStrategy $tenantStrategy;
    private readonly RetryPolicy    $retryPolicy;

    public function __construct(
        private readonly ConnectionConfig $config,
        ?TenantStrategy  $tenantStrategy = null,
        private readonly ?QueryLogger $queryLogger = null,
        ?RetryPolicy      $retryPolicy    = null,
    ) {
        $this->retryPolicy    = $retryPolicy ?? new TransientFailureRetryPolicy();
        $this->connect();
        $this->tenantStrategy = $tenantStrategy ?? match ($this->driverName()) {
            'pgsql' => new PostgreSqlTenantStrategy(),
            'mysql' => new MySqlTenantStrategy(),
            default => new NullTenantStrategy(),
        };
    }

    // ── Health / Auto-reconnect ──────────────────────────────────────────

    /**
     * Verifies the connection is live; reconnects transparently on failure.
     *
     * Safe to call at the start of each request cycle in long-running workers
     * (Swoole, RoadRunner, FrankenPHP) to recover from idle-timeout disconnects.
     *
     * NOT safe inside an active transaction — see ADR-ORM-024.
     *
     * @throws \KaririCode\ORM\Exception\ConnectionException if reconnect also fails
     */
    #[\Override]
    public function ensureConnected(): void
    {
        if (!$this->ping()) {
            $this->reconnect();
        }
    }

    // ── Query Execution ──────────────────────────────────────────────────

    /**
     * Executes a SELECT and returns all rows as associative arrays.
     *
     * @param array<int|string, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    #[\Override]
    public function fetchAll(string $sql, array $bindings = []): array
    {
        $start = hrtime(true);
        $result = $this->executeStatement($sql, $bindings)->fetchAll(\PDO::FETCH_ASSOC);
        $this->logQuery($sql, $bindings, $start);
        return array_values(array_map(self::columns(...), $result));
    }

    /**
     * Executes a SELECT and returns the first row, or null.
     *
     * @param array<int|string, mixed> $bindings
     * @return array<string, mixed>|null
     */
    #[\Override]
    public function fetchOne(string $sql, array $bindings = []): ?array
    {
        $start = hrtime(true);
        $row   = self::rowOrNull($this->executeStatement($sql, $bindings)->fetch(\PDO::FETCH_ASSOC));
        $this->logQuery($sql, $bindings, $start);
        return $row;
    }

    /**
     * Yields one row at a time without loading the full result into memory.
     *
     * Safe for 100k+ row batch processing / ETL pipelines. Entities yielded
     * from a repository's stream() method built on top of this are NOT tracked
     * by UnitOfWork (ADR-ORM-019 §4: read-only iterator).
     *
     * Timing is logged via try/finally so it fires regardless of whether the
     * consumer breaks early — the duration covers cursor-open through last fetch.
     *
     * @param  array<int|string, mixed> $bindings
     * @return \Generator<int, array<string, mixed>>
     */
    #[\Override]
    public function fetchGenerator(string $sql, array $bindings = []): \Generator
    {
        $start = hrtime(true);
        $stmt  = $this->executeStatement($sql, $bindings);
        try {
            while (($row = self::rowOrNull($stmt->fetch(\PDO::FETCH_ASSOC))) !== null) {
                yield $row;
            }
        } finally {
            $this->logQuery($sql, $bindings, $start);
        }
    }

    /**
     * Executes any SQL statement and returns the PDOStatement.
     *
     * Callers that only need a side-effect (INSERT/UPDATE/DELETE/SET) can
     * ignore the return value.
     *
     * @param array<int|string, mixed> $bindings
     */
    #[\Override]
    public function execute(string $sql, array $bindings = []): int
    {
        $start  = hrtime(true);
        $result = $this->executeStatement($sql, $bindings);
        $this->logQuery($sql, $bindings, $start);
        return $result->rowCount();
    }

    #[\Override]
    public function driverName(): string
    {
        return self::stringOrEmpty($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    #[\Override]
    public function lastInsertId(?string $sequence = null): string
    {
        // PDO answers false or '0' when nothing was inserted on this connection: both read as ''.
        $id = self::stringOrEmpty($this->pdo->lastInsertId($sequence));
        return $id === '0' ? '' : $id;
    }

    /**
     * PDO hands rows back untyped; with FETCH_ASSOC the keys are the column
     * names, so the row is copied once under string keys.
     *
     * @return array<string, mixed>
     */
    private static function columns(mixed $row): array
    {
        if (!is_array($row)) {
            return [];
        }

        return array_combine(
            array_map(static fn(int|string $name): string => (string) $name, array_keys($row)),
            array_values($row),
        );
    }

    /**
     * Hands a statement to the query logger with its duration in milliseconds.
     *
     * @param array<int|string, mixed> $bindings
     * @param int                      $start    hrtime(true) taken before the statement ran
     */
    private function logQuery(string $sql, array $bindings, int $start): void
    {
        $this->queryLogger?->log($sql, $bindings, (hrtime(true) - $start) / 1_000_000);
    }

    /**
     * A fetched row, or null for PDO's false at the end of the result.
     *
     * @return array<string, mixed>|null
     */
    private static function rowOrNull(mixed $row): ?array
    {
        return $row === false ? null : self::columns($row);
    }

    private static function stringOrEmpty(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    // ── Transaction Management ───────────────────────────────────────────

    #[\Override]
    public function beginTransaction(): void
    {
        if ($this->transactionDepth > 0) {
            $this->executeStatement("SAVEPOINT sp_{$this->transactionDepth}");
            ++$this->transactionDepth;
            return;
        }

        $this->pdo->beginTransaction();
        $this->transactionDepth = 1;

        // Transaction-scoped tenancy (PostgreSQL set_config(..., true)) is lost at
        // every COMMIT, so it is re-activated at the start of every outermost
        // transaction — including UnitOfWork flushes. Without this, writes to
        // RLS tables are rejected by the policy's WITH CHECK clause.
        if ($this->activeTenantId !== null && $this->tenantStrategy->requiresTransactionForActivation()) {
            try {
                $this->activateTenant($this->activeTenantId);
            } catch (\Throwable $e) {
                $this->transactionDepth = 0;
                $this->pdo->rollBack();
                throw $e;
            }
        }
    }

    #[\Override]
    public function commit(): void
    {
        if ($this->transactionDepth === 0) {
            throw TransactionException::noActiveTransaction();
        }

        --$this->transactionDepth;

        if ($this->transactionDepth === 0) {
            try {
                $this->pdo->commit();
            } catch (\PDOException $e) {
                throw TransactionException::commitFailed($e->getMessage(), $e);
            } finally {
                $this->tenantStrategy->releaseAdvisoryLocks($this);
            }
        } else {
            $this->executeStatement("RELEASE SAVEPOINT sp_{$this->transactionDepth}");
        }
    }

    #[\Override]
    public function rollBack(): void
    {
        if ($this->transactionDepth === 0) {
            throw TransactionException::noActiveTransaction();
        }

        --$this->transactionDepth;

        if ($this->transactionDepth === 0) {
            try {
                $this->pdo->rollBack();
            } catch (\PDOException $e) {
                throw TransactionException::rollbackFailed($e->getMessage(), $e);
            } finally {
                $this->tenantStrategy->releaseAdvisoryLocks($this);
            }
        } else {
            $this->executeStatement("ROLLBACK TO SAVEPOINT sp_{$this->transactionDepth}");
        }
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
    }

    // ── Tenant Isolation ─────────────────────────────────────────────────

    /**
     * Activates tenant isolation for subsequent queries.
     *
     * Delegates to the injected TenantStrategy. For PostgreSQL this sets the
     * transaction-local app.current_tenant parameter (set_config). For MySQL
     * this is a no-op — isolation is enforced via WHERE clauses in queries.
     *
     * Must be called inside an active transaction for strategies that require
     * it (see TenantStrategy::requiresTransactionForActivation()).
     */
    #[\Override]
    public function setTenantId(string $tenantId): void
    {
        $this->activeTenantId = $tenantId;

        // Transaction-scoped strategies only take effect inside a transaction;
        // outside one, beginTransaction() activates the tenant when it opens.
        if ($this->transactionDepth > 0 || !$this->tenantStrategy->requiresTransactionForActivation()) {
            $this->activateTenant($tenantId);
        }
    }

    #[\Override]
    public function clearTenant(): void
    {
        $this->activeTenantId = null;
    }

    private function activateTenant(string $tenantId): void
    {
        try {
            $this->tenantStrategy->activate($this, $tenantId);
        } catch (\Throwable $e) {
            throw TenancyException::rlsActivationFailed($tenantId, $e->getMessage(), $e);
        }
    }

    /**
     * Returns the WHERE clause fragment for tenant isolation, or null when
     * the strategy uses server-side enforcement (e.g. PostgreSQL RLS).
     */
    #[\Override]
    public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): ?SqlFragment
    {
        return $this->tenantStrategy->tenantWhereFragment($tenantId, $tenantColumn);
    }

    // ── Advisory Locks ───────────────────────────────────────────────────

    /**
     * Acquires an exclusive advisory lock (blocking).
     *
     * Delegates to TenantStrategy. For PostgreSQL: pg_advisory_xact_lock()
     * (transaction-scoped, auto-releases at COMMIT/ROLLBACK).
     * For databases without advisory locks: no-op, returns true.
     *
     * Must be called inside an active transaction.
     */
    #[\Override]
    public function acquireAdvisoryLock(int $lockKey): void
    {
        if (!$this->tenantStrategy->acquireAdvisoryLock($this, $lockKey)) {
            throw TransactionException::advisoryLockNotAcquired($lockKey);
        }
    }

    /**
     * Attempts a non-blocking advisory lock acquisition.
     *
     * Returns false immediately when the lock is unavailable.
     * Returns true when locking is not supported (NullTenantStrategy).
     */
    #[\Override]
    public function tryAdvisoryLock(int $lockKey): bool
    {
        return $this->tenantStrategy->tryAdvisoryLock($this, $lockKey);
    }

    // ── Health ───────────────────────────────────────────────────────────

    #[\Override]
    public function ping(): bool
    {
        try {
            $this->pdo->query('SELECT 1');
            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    #[\Override]
    public function reconnect(): void
    {
        if ($this->transactionDepth > 0) {
            throw TransactionException::reconnectInsideTransaction();
        }

        $this->connect();
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * @param array<int|string, mixed> $bindings
     */
    private function executeStatement(string $sql, array $bindings = []): \PDOStatement
    {
        $attempt = 1;

        while (true) {
            try {
                $stmt = $this->pdo->prepare($sql);
                foreach (array_keys($bindings) as $key) {
                    $stmt->bindValue(
                        is_int($key) ? $key + 1 : ":{$key}",
                        $bindings[$key],
                        $this->pdoType($bindings[$key]),
                    );
                }
                $stmt->execute();
                return $stmt;
            } catch (\PDOException $e) {
                // Never retry inside a transaction — caller must replay (ADR-ORM-024)
                $canRetry = $this->transactionDepth === 0
                    && $this->retryPolicy->shouldRetry($e, $attempt);

                if (!$canRetry) {
                    throw QueryException::executionFailed($sql, (string) $e->getCode(), $e);
                }

                usleep($this->retryPolicy->delayMilliseconds($e, $attempt) * 1000);
                $this->reconnect();
                ++$attempt;
            }
        }
    }

    private function connect(): void
    {
        try {
            $this->pdo = new \PDO(
                $this->config->dsn,
                $this->config->username,
                $this->config->password,
                [
                    \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE  => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES    => false,
                    \PDO::ATTR_STRINGIFY_FETCHES   => false,
                    \PDO::ATTR_TIMEOUT             => $this->config->connectTimeoutSeconds,
                ],
            );
        } catch (\PDOException $e) {
            throw ConnectionException::connectionFailed($this->config->dsn, $e->getMessage(), $e);
        }
    }

    private function pdoType(mixed $value): int
    {
        return match (true) {
            is_null($value)  => \PDO::PARAM_NULL,
            is_bool($value)  => \PDO::PARAM_BOOL,
            is_int($value)   => \PDO::PARAM_INT,
            default          => \PDO::PARAM_STR,
        };
    }
}
