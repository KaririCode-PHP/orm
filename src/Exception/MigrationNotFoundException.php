<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationNotFoundException ───────────────────────────────────────

/**
 * An applied migration version with no Migration object to revert it.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one
 * `catch` for its block.
 * Family Runtime; code 5295 (OrmCode::MigrationNotFound).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$executor->rollback($migrations)` for an applied version with no
 * Migration among them throws forVersion($version).
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MigrationNotFoundException extends RuntimeBase implements MigrationException
{
    /** The migration version. */
    public private(set) string $version = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationNotFound, message: $message, previous: $previous);
    }

    public static function forVersion(string $version): self
    {
        $failure = new self("Applied migration {$version} has no matching Migration object.");
        $failure->version = $version;

        return $failure;
    }
}
