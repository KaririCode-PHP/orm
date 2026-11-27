<?php

declare(strict_types=1);

namespace KaririCode\ORM\Migration;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\MigrationException;

// ── MigrationExecutor ────────────────────────────────────────────────

/**
 * Applies and reverts Migration objects against the database.
 *
 * Each migration runs inside a transaction. If up() or down() throws, the
 * transaction is rolled back and the migration is not marked as applied.
 *
 * The executor respects the _orm_migrations table managed by
 * MigrationRepository to track which versions have been applied.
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
            fn(Migration $m) => !in_array($m->version(), $applied, true),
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
            fn(Migration $m) => !in_array($m->version(), $applied, true),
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
            throw MigrationException::applyFailed($migration->version(), $e->getMessage(), $e);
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
            throw MigrationException::revertFailed($migration->version(), $e->getMessage(), $e);
        }
    }
}
