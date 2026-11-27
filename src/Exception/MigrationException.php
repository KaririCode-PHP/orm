<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── MigrationException ───────────────────────────────────────────────

/**
 * A schema migration could not be applied, reverted or generated.
 *
 * Family: Contract\Exception\Runtime (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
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
        return new self("Migration {$version} failed.", 5292, $previous);
    }

    public static function applyFailed(string $version, string $error, ?\Throwable $previous = null): self
    {
        return new self("Migration {$version} could not be applied: {$error}", 5293, $previous);
    }

    public static function revertFailed(string $version, string $error, ?\Throwable $previous = null): self
    {
        return new self("Migration {$version} could not be reverted: {$error}", 5294, $previous);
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
