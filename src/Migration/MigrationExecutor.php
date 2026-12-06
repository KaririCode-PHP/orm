<?php

declare(strict_types=1);

namespace KaririCode\ORM\Migration;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\MigrationException;

// ── MigrationExecutor ────────────────────────────────────────────────

/**
 * Applies pending migrations in version order and reverts the last applied
 * one, recording versions in _orm_migrations through MigrationRepository.
 *
 * Each migration and its record share a transaction: if up() or down()
 * throws, both roll back and MigrationException carries the error.
 * migrate() returns the versions it applied; rollback() the version it
 * reverted, or null when none is applied; pending() lists what migrate()
 * would run.
 *
 * Preconditions: one migrator at a time: there is no migration lock.
 * rollback() needs the object of the last applied version
 * (MigrationException 5295 otherwise).
 *
 * Thread-safety: stateless between calls.
 *
 * Side effects: schema changes and _orm_migrations writes.
 *
 * Example:
 *
 *     $executor = new MigrationExecutor($connection, new MigrationRepository($connection));
 *     $applied  = $executor->migrate($migrations);
 *
 * References: SPEC-001 §10.3.
 */
final class MigrationExecutor
{
    public function __construct(
        private readonly DatabaseConnection           $connection,
        private readonly MigrationRepository  $repository,
    ) {}

    /**
     * Applies all pending migrations in version order.
     *
     * @param list<Migration> $migrations
     * @return list<string>  applied version strings
     */
    public function migrate(array $migrations): array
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

    /**
     * Reverts the last applied migration.
     *
     * @param list<Migration> $migrations  all known migrations (to look up the last)
     * @return string|null  version string that was reverted, or null if nothing applied
     */
    public function rollback(array $migrations): ?string
    {
        $this->repository->ensureTable();
        $applied = $this->repository->appliedVersions();

        if ($applied === []) {
            return null;
        }

        $lastVersion = end($applied);

        // Find the matching migration object
        foreach ($migrations as $migration) {
            if ($migration->version() === $lastVersion) {
                $this->revertOne($migration);
                return $lastVersion;
            }
        }

        throw MigrationException::migrationNotFound($lastVersion);
    }

    /**
     * Returns all migrations that have not yet been applied.
     *
     * @param list<Migration> $migrations
     * @return list<Migration>
     */
    public function pending(array $migrations): array
    {
        $this->repository->ensureTable();
        $applied = $this->repository->appliedVersions();

        return array_values(array_filter(
            $migrations,
            fn(Migration $m) => !in_array(needle: $m->version(), haystack: $applied, strict: true),
        ));
    }

    // ── Private ──────────────────────────────────────────────────────────

    private function applyOne(Migration $migration): void
    {
        $this->connection->beginTransaction();
        try {
            $migration->up($this->connection);
            $this->repository->markApplied($migration);
            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw MigrationException::applyFailed(version: $migration->version(), error: $e->getMessage(), previous: $e);
        }
    }

    private function revertOne(Migration $migration): void
    {
        $this->connection->beginTransaction();
        try {
            $migration->down($this->connection);
            $this->repository->markReverted($migration);
            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw MigrationException::revertFailed(version: $migration->version(), error: $e->getMessage(), previous: $e);
        }
    }
}
