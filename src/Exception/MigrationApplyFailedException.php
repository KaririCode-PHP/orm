<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationApplyFailedException ────────────────────────────────────

/**
 * A migration that could not be applied; the database error is the previous
 * exception.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one
 * `catch` for its block.
 * Family Runtime; code 5293 (OrmCode::MigrationApplyFailed).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$executor->migrate($migrations)` throws atVersion($version, $e)
 * when up() fails; the changes roll back.
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MigrationApplyFailedException extends RuntimeBase implements MigrationException
{
    /** The migration version. */
    public private(set) string $version = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationApplyFailed, message: $message, previous: $previous);
    }

    public static function atVersion(string $version, ?\Throwable $previous = null): self
    {
        $failure = new self(message: "Migration {$version} could not be applied.", previous: $previous);
        $failure->version = $version;

        return $failure;
    }
}
