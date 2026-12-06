<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── MigrationException ───────────────────────────────────────────────

/**
 * A migration could not be applied or reverted, an applied version has no
 * Migration object, or there was nothing to generate.
 *
 * Family Runtime; codes 5293–5296; 5291 and 5292 (lockAcquisitionFailed,
 * executionFailed) are reserved and not thrown by the ORM.
 *
 * Preconditions: applyFailed() and revertFailed() append the driver's error
 * text, which can quote values from the failing statement.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: a migration whose up() SQL fails makes
 * `$executor->migrate($migrations)` throw applyFailed().
 *
 * References: Spec V4.3.3 §8.4; SPEC-001 §10.3.
 *
 * @since 4.7.0
 */
final class MigrationException extends \RuntimeException implements OrmException, Runtime
{
    public static function lockAcquisitionFailed(string $lockKey): self
    {
        return new self('Another process holds the migration lock.', 5291);
    }

    public static function executionFailed(string $version, string $error, ?\Throwable $previous = null): self
    {
        return new self(message: "Migration {$version} failed.", code: 5292, previous: $previous);
    }

    public static function applyFailed(string $version, string $error, ?\Throwable $previous = null): self
    {
        return new self(message: "Migration {$version} could not be applied: {$error}", code: 5293, previous: $previous);
    }

    public static function revertFailed(string $version, string $error, ?\Throwable $previous = null): self
    {
        return new self(message: "Migration {$version} could not be reverted: {$error}", code: 5294, previous: $previous);
    }

    public static function migrationNotFound(string $version): self
    {
        return new self("Applied migration {$version} has no matching Migration object.", 5295);
    }

    public static function nothingToGenerate(): self
    {
        return new self('No schema differences or auditable entities: nothing to generate.', 5296);
    }
}
