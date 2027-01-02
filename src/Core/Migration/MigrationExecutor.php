<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Migration;

use KaririCode\ORM\Exception\MigrationRevertFailedException;
use KaririCode\ORM\Exception\MigrationNotFoundException;
use KaririCode\ORM\Exception\MigrationLockNotAcquiredException;
use KaririCode\ORM\Exception\MigrationApplyFailedException;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Exception\MigrationInTransactionException;
use KaririCode\ORM\Exception\MigrationVersionTakenException;

// ── MigrationExecutor ────────────────────────────────────────────────

/**
 * Applies pending migrations in version order and reverts the one that was
 * applied last, recording versions in _orm_migrations through
 * MigrationRepository. A migration that arrives late, with a version below
 * others that are applied, is applied too; rollback() reverts it first,
 * because those ran without it.
 *
 * On transactional DDL engines the migration and history roll back together.
 * MySQL DDL can commit implicitly. The history write then has its own
 * transaction and partially applied schema changes need reconciliation.
 * migrate() returns the versions it applied; rollback() the version it
 * reverted, or null when none is applied. dryRun() lists what migrate()
 * would run, in its order, and only reads; pending() lists the same in the
 * order given and creates _orm_migrations when it is missing.
 *
 * migrate() and rollback() run while the session holds the migration lock
 * (LOCK_KEY on PostgreSQL, LOCK_NAME on MySQL and MariaDB), so concurrent
 * migrators take turns: the second waits up to $lockTimeoutSeconds, then
 * throws MigrationLockNotAcquiredException. The lock is session-scoped, outlives the
 * per-migration transactions and is released when the run ends, failed or
 * not.
 *
 * Preconditions: each migration has a version of its own; two that share one
 * are refused before the lock and before any up() or down()
 * (MigrationVersionTakenException). rollback() needs the object of the last
 * applied version (MigrationNotFoundException otherwise). SQLite takes no
 * lock: it allows one writer per database file.
 *
 * Thread-safety: stateless between calls.
 *
 * Side effects: schema changes and _orm_migrations writes.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DatabaseConnection;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Migration\Migration;
 * use KaririCode\ORM\Core\Migration\MigrationExecutor;
 * use KaririCode\ORM\Core\Migration\MigrationRepository;
 *
 * final class AddOrderNote implements Migration
 * {
 *     public function version(): string { return '20261206_100000_000000'; }
 *     public function description(): string { return 'Add a note to orders'; }
 *
 *     public function up(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('ALTER TABLE orders ADD COLUMN note TEXT');
 *     }
 *
 *     public function down(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('ALTER TABLE orders DROP COLUMN note');
 *     }
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER)');
 *
 * $executor = new MigrationExecutor($db, new MigrationRepository($db));
 *
 * assert($executor->migrate([new AddOrderNote()]) === ['20261206_100000_000000']);
 * assert($executor->migrate([new AddOrderNote()]) === []);
 * assert($executor->rollback([new AddOrderNote()]) === '20261206_100000_000000');
 * ```
 *
 * References: SPEC-001 §10.3; ADR-023; PostgreSQL manual, Advisory Lock
 * Functions (pg_try_advisory_lock); MySQL 8.4 manual, Locking Functions
 * (GET_LOCK).
 *
 * @api
 */
final class MigrationExecutor
{
    /** PostgreSQL session advisory-lock key of a migration run: the first 15 hex digits of sha1('kariricode/orm migrations'). */
    public const int LOCK_KEY = 0x64137e90f926722;

    /** MySQL/MariaDB GET_LOCK() name of a migration run. */
    public const string LOCK_NAME = 'kariricode_orm_migrations';

    /** @param int $lockTimeoutSeconds how long a run waits for another migrator's lock before 5291 */
    public function __construct(
        private readonly DatabaseConnection  $connection,
        private readonly MigrationRepository $repository,
        private readonly int                 $lockTimeoutSeconds = 60,
    ) {}

    /**
     * Applies all pending migrations in version order.
     *
     * @param list<Migration> $migrations
     * @return list<string>  applied version strings
     * @throws MigrationVersionTakenException 5297 when two of them have the same version
     * @throws MigrationInTransactionException on MySQL, when the caller has a transaction open
     * @throws MigrationLockNotAcquiredException when another migrator holds the lock for too long
     * @throws MigrationApplyFailedException when one fails; those before it stay applied
     */
    public function migrate(array $migrations): array
    {
        self::refuseSharedVersions($migrations);

        return $this->locked(fn(): array => $this->migrateUnlocked($migrations));
    }

    /**
     * Reverts the migration that was applied last, whatever its version.
     *
     * @param list<Migration> $migrations  all known migrations (to look up the last)
     * @return string|null  version string that was reverted, or null if nothing applied
     * @throws MigrationVersionTakenException 5297 when two of them have the same version
     * @throws MigrationInTransactionException on MySQL, when the caller has a transaction open
     * @throws MigrationLockNotAcquiredException when another migrator holds the lock for too long
     * @throws MigrationNotFoundException when $migrations lacks the one that was applied last
     * @throws MigrationRevertFailedException when its down() fails, which changes nothing
     */
    public function rollback(array $migrations): ?string
    {
        self::refuseSharedVersions($migrations);

        return $this->locked(fn(): ?string => $this->rollbackUnlocked($migrations));
    }

    /**
     * What migrate() would apply, in its order. It reads only: a missing _orm_migrations stays missing.
     *
     * @param list<Migration> $migrations
     * @return list<Migration>
     * @throws MigrationVersionTakenException 5297 when two of them have the same version
     */
    public function dryRun(array $migrations): array
    {
        self::refuseSharedVersions($migrations);
        $applied = $this->repository->exists() ? $this->repository->appliedVersions() : [];
        $pending = array_values(array_filter($migrations, static fn(Migration $m): bool => !in_array(needle: $m->version(), haystack: $applied, strict: true)));
        usort($pending, static fn(Migration $a, Migration $b): int => strcmp($a->version(), $b->version()));

        return $pending;
    }

    /**
     * What is not applied yet, in the order given. It creates _orm_migrations when missing.
     *
     * @param list<Migration> $migrations
     * @return list<Migration>
     * @throws MigrationVersionTakenException 5297 when two of them have the same version
     */
    public function pending(array $migrations): array
    {
        self::refuseSharedVersions($migrations);
        $this->repository->ensureTable();
        $applied = $this->repository->appliedVersions();

        return array_values(array_filter(
            $migrations,
            fn(Migration $m) => !in_array(needle: $m->version(), haystack: $applied, strict: true),
        ));
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * The history knows a migration by its version alone: of two that share one, the second would be skipped or
     * fail halfway, and a rollback could run the down() of the other.
     *
     * @param list<Migration> $migrations
     */
    private static function refuseSharedVersions(array $migrations): void
    {
        $owners = [];
        foreach ($migrations as $migration) {
            $version = $migration->version();
            if (isset($owners[$version])) {
                throw MigrationVersionTakenException::sharedBy(version: $version, first: $owners[$version], second: get_debug_type($migration));
            }
            $owners[$version] = get_debug_type($migration);
        }
    }

    /**
     * @param list<Migration> $migrations
     * @return list<string>
     */
    private function migrateUnlocked(array $migrations): array
    {
        $this->repository->ensureTable();
        $applied = $this->repository->appliedVersions();
        $pending = array_filter(
            $migrations,
            fn(Migration $m) => !in_array(needle: $m->version(), haystack: $applied, strict: true),
        );

        usort($pending, fn(Migration $a, Migration $b) => strcmp($a->version(), $b->version()));

        $executed = [];
        foreach ($pending as $migration) {
            $this->applyOne($migration);
            $executed[] = $migration->version();
        }

        return $executed;
    }

    /** @param list<Migration> $migrations */
    private function rollbackUnlocked(array $migrations): ?string
    {
        $this->repository->ensureTable();
        $lastVersion = $this->repository->lastApplied();

        if ($lastVersion === null) {
            return null;
        }

        // Find the matching migration object
        foreach ($migrations as $migration) {
            if ($migration->version() === $lastVersion) {
                $this->revertOne($migration);
                return $lastVersion;
            }
        }

        throw MigrationNotFoundException::forVersion($lastVersion);
    }

    /**
     * Runs $run while this session holds the migration lock, so two migrators
     * never apply the same version. The lock is session-scoped (it outlives the
     * per-migration transactions): pg_try_advisory_lock() polled until the
     * timeout on PostgreSQL, GET_LOCK() on MySQL and MariaDB. SQLite allows one
     * writer per database file and takes none.
     *
     * @template T
     * @param \Closure(): T $run
     * @return T
     */
    private function locked(\Closure $run): mixed
    {
        $driver = $this->connection->driverName();
        if ($driver === 'mysql' && $this->connection->inTransaction()) {
            throw MigrationInTransactionException::onMySql();
        }
        $this->acquireLock($driver);

        try {
            return $run();
        } finally {
            $this->releaseLock($driver);
        }
    }

    private function acquireLock(string $driver): void
    {
        $acquired = match ($driver) {
            'pgsql' => $this->pollPostgreSqlLock(),
            'mysql' => filter_var(
                $this->connection->fetchOne('SELECT GET_LOCK(:name, :timeout) AS acquired', ['name' => self::LOCK_NAME, 'timeout' => $this->lockTimeoutSeconds])['acquired'] ?? null,
                FILTER_VALIDATE_INT,
            ) === 1,
            default => true,
        };

        if (!$acquired) {
            throw MigrationLockNotAcquiredException::heldBy($driver === 'mysql' ? self::LOCK_NAME : (string) self::LOCK_KEY);
        }
    }

    private function pollPostgreSqlLock(): bool
    {
        $deadline = microtime(true) + (float) $this->lockTimeoutSeconds;
        do {
            $row = $this->connection->fetchOne('SELECT pg_try_advisory_lock(:key) AS acquired', ['key' => self::LOCK_KEY]);
            if (($row['acquired'] ?? false) === true) {
                return true;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function releaseLock(string $driver): void
    {
        match ($driver) {
            'pgsql' => $this->connection->fetchOne('SELECT pg_advisory_unlock(:key) AS released', ['key' => self::LOCK_KEY]),
            'mysql' => $this->connection->fetchOne('SELECT RELEASE_LOCK(:name) AS released', ['name' => self::LOCK_NAME]),
            default => null,
        };
    }

    /** @param \Closure(DatabaseConnection): void $body */
    private function runBody(\Closure $body): void
    {
        try {
            $body($this->connection);
        } finally {
            if ($this->connection instanceof \KaririCode\ORM\Core\Connection\Connection) {
                $this->connection->resumeMigrationTransaction();
            }
        }
    }

    private function applyOne(Migration $migration): void
    {
        $this->connection->beginTransaction();
        try {
            $this->runBody($migration->up(...));
            $this->repository->markApplied($migration);
            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw MigrationApplyFailedException::atVersion(version: $migration->version(), previous: $e);
        }
    }

    private function revertOne(Migration $migration): void
    {
        $this->connection->beginTransaction();
        try {
            $this->runBody($migration->down(...));
            $this->repository->markReverted($migration);
            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw MigrationRevertFailedException::atVersion(version: $migration->version(), previous: $e);
        }
    }
}
