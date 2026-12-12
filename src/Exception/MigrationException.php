<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationException ───────────────────────────────────────────────

/**
 * A migration could not be applied or reverted, an applied version has no
 * Migration object, another session held the migration lock past the
 * timeout, a generated version already exists, or there was nothing to
 * generate.
 *
 * Family Runtime; codes 5291 and 5293–5297; 5292 (executionFailed) is
 * reserved and not thrown by the ORM.
 *
 * Preconditions: applyFailed() and revertFailed() append the driver's error
 * text, which can quote values from the failing statement.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: a migration whose up() SQL fails makes
 * `$executor->migrate($migrations)` throw applyFailed(); a second migrator
 * started meanwhile waits for the lock, then throws lockAcquisitionFailed().
 *
 * References: Spec V4.3.3 §8.4; SPEC-001 §10.3.
 *
 * @since 4.7.0
 *
 * @api
 */
final class MigrationException extends RuntimeBase implements OrmException
{
    /** $lockKey names the advisory lock (PostgreSQL key or MySQL lock name), never a value from the schema. */
    public static function lockAcquisitionFailed(string $lockKey): self
    {
        return new self(OrmCode::MigrationLockNotAcquired, "Another session held the migration lock ({$lockKey}) past the timeout.");
    }

    public static function executionFailed(string $version, string $error, ?\Throwable $previous = null): self
    {
        return new self(errorCode: OrmCode::MigrationExecutionFailed, message: "Migration {$version} failed.", previous: $previous);
    }

    public static function applyFailed(string $version, string $error, ?\Throwable $previous = null): self
    {
        return new self(errorCode: OrmCode::MigrationApplyFailed, message: "Migration {$version} could not be applied: {$error}", previous: $previous);
    }

    public static function revertFailed(string $version, string $error, ?\Throwable $previous = null): self
    {
        return new self(errorCode: OrmCode::MigrationRevertFailed, message: "Migration {$version} could not be reverted: {$error}", previous: $previous);
    }

    public static function migrationNotFound(string $version): self
    {
        return new self(OrmCode::MigrationNotFound, "Applied migration {$version} has no matching Migration object.");
    }

    /** A migration file of that version already exists: generating again never overwrites it. */
    public static function versionTaken(string $version): self
    {
        return new self(OrmCode::MigrationVersionTaken, "Migration {$version} already exists; it is not overwritten.");
    }

    public static function nothingToGenerate(): self
    {
        return new self(OrmCode::NothingToGenerate, 'No schema differences or auditable entities: nothing to generate.');
    }
}
