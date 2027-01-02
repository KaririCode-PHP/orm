<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection;

use KaririCode\ORM\Exception\RollbackFailedException;
use KaririCode\ORM\Exception\RlsActivationFailedException;
use KaririCode\ORM\Exception\ReconnectInsideTransactionException;
use KaririCode\ORM\Exception\NoActiveTransactionException;
use KaririCode\ORM\Exception\CommitFailedException;
use KaririCode\ORM\Exception\AdvisoryLockNotAcquiredException;
use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
use KaririCode\ORM\Core\Connection\Strategy\NullTenantStrategy;
use KaririCode\ORM\Core\Connection\Strategy\PostgreSqlTenantStrategy;
use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\KeyedCommitCallbacks;
use KaririCode\ORM\Contract\QueryLogger;
use KaririCode\ORM\Exception\ConnectionException;
use KaririCode\ORM\Exception\ConnectionQuarantinedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\TransactionException;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── Connection ───────────────────────────────────────────────────────

/**
 * The ORM's DatabaseConnection: one PDO handle with savepoint-nested
 * transactions, tenant activation, advisory locks, retries and query
 * logging. All SQL is built upstream.
 *
 * The constructor connects (ERRMODE_EXCEPTION, native prepares, no
 * stringified fetches) and picks the TenantStrategy from the driver when
 * none is given: pgsql → PostgreSQL, mysql → MySQL, others → Null.
 * beginTransaction() nests with SAVEPOINT sp_N; the outermost one also
 * re-activates the tenant set by setTenantId(), and the outermost COMMIT or
 * ROLLBACK releases the strategy's advisory locks. afterCommit() callbacks
 * wait for the outermost COMMIT and are dropped by the ROLLBACK of their
 * level (the savepoint's or the whole transaction's). Outside a transaction a
 * statement that fails with a transient error is retried after a reconnect,
 * per the RetryPolicy; inside one it never is. When the database gives up the
 * transaction, as InnoDB does on a deadlock and PostgreSQL at any failure, no
 * statement is sent and no commit() succeeds until the rollBack() that ends it.
 *
 * Preconditions: never retry blindly after execution loses its connection.
 * The ORM drops its handle and the caller reconciles the operation using a
 * fresh session. reconnect() inside a transaction throws
 * TransactionException. Errors redact credentials from the DSN.
 *
 * Thread-safety: one connection per worker or coroutine; transaction depth
 * and the active tenant are per-instance state.
 *
 * Side effects: network I/O and database state; usleep() between retries.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 *
 * $connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $connection->execute('CREATE TABLE orders (id INTEGER, status TEXT)');
 *
 * $connection->beginTransaction();
 * $connection->execute("INSERT INTO orders VALUES (1, 'open')");
 * $connection->beginTransaction();                          // a savepoint
 * $connection->execute("INSERT INTO orders VALUES (2, 'open')");
 * $connection->rollBack();
 * $connection->commit();
 *
 * $open = $connection->fetchAll('SELECT id FROM orders WHERE status = :s', ['s' => 'open']);
 * assert($open === [['id' => 1]]);
 * ```
 *
 * References: ADR-006, ADR-007, ADR-013, ADR-026, ADR-027; SPEC-001 §6.1, §6.3.
 *
 * @api
 */
final class Connection implements KeyedCommitCallbacks
{
    private \PDO $pdo;
    private int $transactionDepth = 0;
    private bool $quarantined = false;

    /** What the database did to the open transaction, until the rollback that ends it. */
    private ?AbortedTransaction $aborted = null;

    /** @var array<int, array<int|string, \Closure(): void>> afterCommit() callbacks per open transaction level, 1 = outermost */
    private array $afterCommit = [];
    /** @var array<int, array<string, \Closure(): void>> */
    private array $onDiscard = [];
    private ?string $activeTenantId = null;
    private readonly TenantStrategy $tenantStrategy;
    private readonly RetryPolicy    $retryPolicy;

    /** @param ConnectionConfig|\Closure(): object $config Dedicated PDO factory, e.g. a DBAL nativeConnection callable. */
    public function __construct(
        private readonly ConnectionConfig|\Closure $config,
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
     * Inside a transaction a failed ping throws TransactionException instead of
     * reconnecting: the transaction is lost and the caller replays it (SPEC-001 §6.3).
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
        $result = $this->executeLogged(sql: $sql, bindings: $bindings, start: $start)->fetchAll(\PDO::FETCH_ASSOC);
        $this->logQuery(sql: $sql, bindings: $bindings, start: $start);

        $rows = [];
        foreach ($result as $row) {
            $rows[] = self::columns($row);
        }

        return $rows;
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
        $row   = self::rowOrNull($this->executeLogged(sql: $sql, bindings: $bindings, start: $start)->fetch(\PDO::FETCH_ASSOC));
        $this->logQuery(sql: $sql, bindings: $bindings, start: $start);
        return $row;
    }

    /**
     * Yields one row at a time without loading the full result into memory.
     *
     * Safe for 100k+ row batch processing / ETL pipelines. Entities yielded
     * from a repository's stream() method built on top of this are NOT tracked
     * by UnitOfWork (AbstractRepository::stream()).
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
        $stmt  = $this->executeLogged(sql: $sql, bindings: $bindings, start: $start);
        try {
            while (($row = self::rowOrNull($stmt->fetch(\PDO::FETCH_ASSOC))) !== null) {
                yield $row;
            }
        } finally {
            $this->logQuery(sql: $sql, bindings: $bindings, start: $start);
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
        $result = $this->executeLogged(sql: $sql, bindings: $bindings, start: $start);
        $this->logQuery(sql: $sql, bindings: $bindings, start: $start);
        return $result->rowCount();
    }

    #[\Override]
    public function driverName(): string
    {
        $this->assertUsable();
        return self::stringOrEmpty($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    #[\Override]
    public function lastInsertId(?string $sequence = null): string
    {
        $this->assertUsable();
        // PDO answers false or '0' when nothing was inserted on this connection: both read as ''.
        $id = self::stringOrEmpty($this->pdo->lastInsertId($sequence));
        return $id === '0' ? '' : $id;
    }

    /**
     * Use the PDO::FETCH_ASSOC row directly. PHP already applies its array-key
     * rules to column names (for example, numeric aliases).
     *
     * @return array<string, mixed>
     */
    private static function columns(mixed $row): array
    {
        if (!is_array($row)) {
            return [];
        }

        /** @var array<string, mixed> $row The PDO FETCH_ASSOC column-name map. */
        return $row;
    }

    /**
     * Hands a statement to the query logger with its duration in milliseconds.
     *
     * @param array<int|string, mixed> $bindings
     * @param int                      $start    hrtime(true) taken before the statement ran
     */
    private function logQuery(string $sql, array $bindings, int $start): void
    {
        $this->queryLogger?->log(sql: $sql, bindings: $bindings, durationMs: (hrtime(true) - $start) / 1_000_000);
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
        $this->assertUsable();
        if ($this->transactionDepth > 0) {
            $this->executeStatement("SAVEPOINT sp_{$this->transactionDepth}");
            ++$this->transactionDepth;
            return;
        }

        $this->pdo->beginTransaction();
        $this->transactionDepth = 1;
        $this->afterCommit      = [];

        // Transaction-scoped tenancy (PostgreSQL set_config(..., true)) is lost at
        // every COMMIT, so it is re-activated at the start of every outermost
        // transaction — including UnitOfWork flushes. Without this, writes to
        // RLS tables are rejected by the policy's WITH CHECK clause.
        if ($this->activeTenantId !== null && $this->tenantStrategy->requiresTransactionForActivation()) {
            try {
                $this->activateTenant($this->activeTenantId);
            } catch (\Throwable $e) {
                TransactionRollback::afterFailure($this, $e);
                throw $e;
            }
        }
    }

    /**
     * MySQL DDL can commit the migration body implicitly. Restore the
     * transaction for its history write, never for ordinary session work.
     * @internal
     */
    public function resumeMigrationTransaction(): void
    {
        if ($this->transactionDepth === 1 && $this->driverName() === 'mysql' && !$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
        }
    }

    #[\Override]
    public function commit(): void
    {
        $this->assertUsable();
        if ($this->transactionDepth === 0) {
            throw NoActiveTransactionException::toEnd();
        }

        $level = $this->transactionDepth;

        if ($level === 1) {
            $this->commitOutermost();
            return;
        }

        $parent = $level - 1;
        $this->executeStatement("RELEASE SAVEPOINT sp_{$parent}");
        $this->transactionDepth = $parent;
        // Promote callbacks (including their keys) only after RELEASE succeeds.
        $this->afterCommit[$parent] = [...$this->afterCommit[$parent] ?? [], ...$this->afterCommit[$level] ?? []];
        unset($this->afterCommit[$level]);
        if (isset($this->onDiscard[$level])) {
            $this->onDiscard[$parent] = ($this->onDiscard[$parent] ?? []) + $this->onDiscard[$level];
            unset($this->onDiscard[$level]);
        }
    }

    private function commitOutermost(): void
    {
        if ($this->aborted !== null) {
            // PostgreSQL would answer this COMMIT with a rollback, and PDO says nothing of it.
            $this->rollBackRejected($this->aborted->failure);
        }

        $callbacks = $this->afterCommit[1] ?? [];
        $this->transactionDepth = 0;
        $this->afterCommit = [];
        try {
            $this->pdo->commit();
        } catch (\PDOException $error) {
            $this->recoverRejectedCommit($error);
        }

        $this->onDiscard = [];
        self::runAll([$this->releaseAdvisoryLocks(...), ...$callbacks]);
    }

    private function recoverRejectedCommit(\PDOException $error): never
    {
        // A rejected commit (e.g. a deferred constraint) can leave PDO inside
        // the transaction. Never expose that transaction as idle.
        if ($this->isTransportFailure($error) || !$this->pdo->inTransaction()) {
            $this->quarantine();
            throw CommitFailedException::outcomeUnknown($error);
        }

        $this->transactionDepth = 1;
        $this->rollBackRejected($error);
    }

    private function rollBackRejected(\Throwable $error): never
    {
        try {
            $this->rollBack();
        } catch (\Throwable $cleanup) {
            throw RollbackFailedException::afterFailure(CommitFailedException::outcomeUnknown($error), $cleanup);
        }
        throw CommitFailedException::byDatabase($error);
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->assertUsable();
        if ($this->transactionDepth === 0) {
            throw NoActiveTransactionException::toEnd();
        }

        // What waited for this level's commit is dropped with it
        $this->transactionDepth === 1 ? $this->rollBackOutermost() : $this->rollBackSavepoint($this->transactionDepth - 1);
    }

    private function rollBackOutermost(): void
    {
        $isGone = $this->aborted !== null && $this->aborted->isGone;
        $this->transactionDepth = 0;
        $this->aborted          = null;
        $this->afterCommit      = [];
        try {
            // A migration can have opened another one for its history.
            if (!$isGone || $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->discardSince(1);
        } catch (\PDOException $e) {
            $this->quarantine();
            throw RollbackFailedException::byDatabase($e);
        } finally {
            if (!$this->quarantined) {
                $this->releaseAdvisoryLocks();
            }
        }
    }

    private function rollBackSavepoint(int $parent): void
    {
        // A transaction that is gone took its savepoints with it. One that is
        // still open is usable again from the savepoint on.
        if ($this->aborted === null || !$this->aborted->isGone) {
            $this->send("ROLLBACK TO SAVEPOINT sp_{$parent}");
            $this->aborted = null;
        }

        unset($this->afterCommit[$this->transactionDepth]);
        $this->transactionDepth = $parent;
        $this->discardSince($parent + 1);
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
    }

    #[\Override]
    public function afterCommit(\Closure $callback): void
    {
        $this->assertUsable();
        if ($this->transactionDepth > 0) {
            $this->afterCommit[$this->transactionDepth][] = $callback;
        } else {
            self::runAll([$callback]);
        }
    }

    #[\Override]
    public function hasCommitKey(string $key): bool
    {
        $key = ':' . $key; // Preserve numeric-looking keys through array spread.
        foreach ($this->afterCommit as $callbacks) {
            if (isset($callbacks[$key])) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    public function afterCommitOnce(string $key, \Closure $callback): bool
    {
        $this->assertUsable();
        if ($this->transactionDepth === 0) {
            throw NoActiveTransactionException::toEnd();
        }
        if ($this->hasCommitKey($key)) {
            return false;
        }

        $this->afterCommit[$this->transactionDepth][':' . $key] = $callback;

        return true;
    }

    #[\Override]
    public function onTransactionDiscard(string $key, \Closure $invalidate): void
    {
        $this->assertUsable();
        if ($this->transactionDepth === 0) {
            throw NoActiveTransactionException::toEnd();
        }

        $this->onDiscard[$this->transactionDepth][':' . $key] = $invalidate;
    }

    private function discardSince(int $level): void
    {
        $invalidations = [];
        foreach ($this->onDiscard as $depth => $callbacks) {
            if ($depth >= $level) {
                $invalidations += $callbacks;
                unset($this->onDiscard[$depth]);
            }
        }

        self::runAll($invalidations);
    }

    // ── Tenant Isolation ─────────────────────────────────────────────────

    /**
     * Activates tenant isolation for subsequent queries.
     *
     * Delegates to the injected TenantStrategy. For PostgreSQL this sets the
     * transaction-local app.current_tenant parameter (set_config). For MySQL
     * this is a no-op — isolation is enforced via WHERE clauses in queries.
     *
     * Outside a transaction, a strategy that needs one (PostgreSQL, see
     * TenantStrategy::requiresTransactionForActivation()) takes effect at the
     * next outermost beginTransaction().
     */
    #[\Override]
    public function setTenantId(string $tenantId): void
    {
        $this->assertUsable();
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
            throw RlsActivationFailedException::forTenant(tenantId: $tenantId, previous: $e);
        }
    }

    /**
     * The strategy's tenant predicate for WHERE-based isolation, or null when
     * the database enforces it itself (PostgreSQL RLS) or there is none.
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
        $this->assertUsable();
        if (!$this->tenantStrategy->acquireAdvisoryLock($this, $lockKey)) {
            throw AdvisoryLockNotAcquiredException::heldElsewhere($lockKey);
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
        $this->assertUsable();
        return $this->tenantStrategy->tryAdvisoryLock($this, $lockKey);
    }

    // ── Health ───────────────────────────────────────────────────────────

    #[\Override]
    public function ping(): bool
    {
        if ($this->quarantined) {
            return false;
        }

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
        $this->assertUsable();
        if ($this->transactionDepth > 0) {
            throw ReconnectInsideTransactionException::wouldDiscard();
        }

        $this->connect();
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * Runs every callback, even after one throws, then rethrows the first
     * exception: one failing observer does not silence the others.
     *
     * @param array<int|string, \Closure(): void> $callbacks
     */
    private static function runAll(array $callbacks): void
    {
        $first = null;
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (\Throwable $e) {
                $first ??= $e;
            }
        }

        if ($first !== null) {
            throw $first;
        }
    }

    /**
     * Logs a statement that fails; one that succeeds is logged by the caller, once its rows are read. What an aborted
     * transaction refuses was not sent, and is not logged.
     *
     * @param array<int|string, mixed> $bindings
     * @param int                      $start    hrtime(true) taken before the statement ran
     */
    private function executeLogged(string $sql, array $bindings, int $start): \PDOStatement
    {
        $this->assertTakesStatements($sql);
        try {
            return $this->send($sql, $bindings);
        } catch (\Throwable $failure) {
            $this->logQuery(sql: $sql, bindings: $bindings, start: $start);
            throw $failure;
        }
    }

    private function executeStatement(string $sql): void
    {
        $this->assertTakesStatements($sql);
        $this->send($sql);
    }

    private function assertTakesStatements(string $sql): void
    {
        $this->assertUsable();
        if ($this->aborted !== null) {
            throw QueryException::inAbortedTransaction(sql: $sql, cause: $this->aborted->failure);
        }
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    private function send(string $sql, array $bindings = []): \PDOStatement
    {
        $wasOpen = $this->transactionDepth > 0 && $this->pdo->inTransaction();
        $attempt = 1;

        while (true) {
            $executing = false;
            try {
                $stmt = $this->pdo->prepare($sql);
                foreach (array_keys($bindings) as $key) {
                    $stmt->bindValue(
                        param: is_int($key) ? $key + 1 : ":{$key}",
                        value: $bindings[$key],
                        type: $this->pdoType($bindings[$key]),
                    );
                }
                $executing = true;
                $stmt->execute();
                return $stmt;
            } catch (\PDOException $e) {
                $this->rejectLostExecution(error: $e, sql: $sql, executing: $executing);
                // Never retry inside a transaction — caller must replay (SPEC-001 §6.3)
                $canRetry = $this->transactionDepth === 0
                    && $this->retryPolicy->shouldRetry($e, $attempt);

                if (!$canRetry) {
                    $this->rejectExecution(sql: $sql, error: $e, wasOpen: $wasOpen);
                }

                usleep($this->retryPolicy->delayMilliseconds($e, $attempt) * 1000);
                $this->reconnect();
                ++$attempt;
            }
        }
    }

    private function rejectLostExecution(\PDOException $error, string $sql, bool $executing): void
    {
        if (!$executing || !$this->isTransportFailure($error)) {
            return;
        }

        // After dispatch the server may already have applied the statement.
        // A retry policy cannot turn transport failure into a known rollback.
        $this->quarantine();
        throw QueryException::executionFailed(sql: $sql, sqlState: '08007', previous: $error);
    }

    private function isTransportFailure(\PDOException $error): bool
    {
        if ($this->driverName() === 'pgsql') {
            // libpq knows. A loss has many texts, and the server answers with class 08 over a connection that goes on.
            return $this->pdo->getAttribute(\PDO::ATTR_CONNECTION_STATUS) === 'Bad connection.';
        }

        return str_starts_with((string) $error->getCode(), '08')
            || in_array(needle: $error->errorInfo[1] ?? null, haystack: [2006, 2013, 2055], strict: true)
            || (new TransientFailureRetryPolicy())->isRetryable($error->getMessage());
    }

    private function releaseAdvisoryLocks(): void
    {
        try {
            $this->tenantStrategy->releaseAdvisoryLocks($this);
        } catch (\Throwable $failure) {
            $this->quarantine();
            throw $failure;
        }
    }

    private function quarantine(): void
    {
        $this->quarantined = true;
        $this->transactionDepth = 0;
        $this->aborted = null;
        $this->afterCommit = [];
        $this->activeTenantId = null;
        unset($this->pdo);
        $this->discardSince(1);
    }

    private function assertUsable(): void
    {
        if ($this->quarantined) {
            throw ConnectionQuarantinedException::afterUnconfirmedResult();
        }
    }

    /** @throws QueryException always */
    private function rejectExecution(string $sql, \PDOException $error, bool $wasOpen): never
    {
        $failure = QueryException::executionFailed(sql: $sql, sqlState: (string) $error->getCode(), previous: $error);
        if ($wasOpen) {
            $this->aborted = $this->abortedBy($failure, $error);
        }

        throw $failure;
    }

    /** What a failure did to the transaction that was open before it, or null when it goes on (ADR-026). */
    private function abortedBy(QueryException $failure, \PDOException $error): ?AbortedTransaction
    {
        $driver = $this->driverName();
        if ($driver === 'pgsql') {
            // Every error of the server costs the transaction. PDO's own, with no driver code, never got there.
            return ($error->errorInfo[1] ?? 0) === 0 ? null : new AbortedTransaction(failure: $failure, isGone: false);
        }

        if ($driver === 'mysql') {
            // MySQL commits what is open before a statement that changes the schema, also when that one fails.
            if (!self::isDataStatement($failure->sql)) {
                return null;
            }

            // An answer tells PDO whether the server still has the transaction. An error does not.
            $this->ping();
        }

        return $this->pdo->inTransaction() ? null : new AbortedTransaction(failure: $failure, isGone: true);
    }

    private static function isDataStatement(string $sql): bool
    {
        return preg_match('~^(?:\s|\(|/\*.*?\*/|(?:--\s|\#)[^\n]*\n)*+(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|WITH|CALL|LOAD\s+DATA)\b~is', $sql) === 1;
    }

    private function connect(): void
    {
        if ($this->config instanceof \Closure) {
            $native = ($this->config)();
            if (!$native instanceof \PDO || $native->inTransaction()) {
                throw ConnectionException::invalidNativeHandle();
            }
            $native->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $native->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, false);
            $this->pdo = $native;
            if ($this->driverName() !== 'sqlite') {
                $native->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
            }
            $this->useUtcSession();

            return;
        }
        try {
            $this->pdo = new \PDO(
                dsn: $this->config->dsn,
                username: $this->config->username,
                password: $this->config->password,
                options: [
                    \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE  => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES    => false,
                    \PDO::ATTR_STRINGIFY_FETCHES   => false,
                    \PDO::ATTR_TIMEOUT             => $this->config->connectTimeoutSeconds,
                ],
            );
            $this->useUtcSession();
        } catch (\PDOException $e) {
            throw ConnectionException::connectionFailed(dsn: $this->config->dsn, previous: $e);
        }
    }

    /**
     * The session reads and writes in UTC: DateTimeImmutableConverter binds UTC
     * wall-clock time without an offset, which PostgreSQL would otherwise read in
     * the server's TimeZone, and NOW() defaults follow suit. SQLite has no zones.
     */
    private function useUtcSession(): void
    {
        match ($this->driverName()) {
            'pgsql' => $this->pdo->exec("SET TIME ZONE 'UTC'"),
            'mysql' => $this->pdo->exec("SET time_zone = '+00:00'"),
            default => null,
        };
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
