<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationExecutionFailedException ────────────────────────────────

/**
 * A migration whose statements failed; the database error is the previous
 * exception.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one
 * `catch` for its block.
 * Family Runtime; code 5292 (OrmCode::MigrationExecutionFailed).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: a migration runner reports failed statements of a version with
 * atVersion($version, $e); MigrationExecutor raises the apply and revert
 * failures instead.
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MigrationExecutionFailedException extends RuntimeBase implements MigrationException
{
    /** The migration version. */
    public private(set) string $version = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationExecutionFailed, message: $message, previous: $previous);
    }

    public static function atVersion(string $version, ?\Throwable $previous = null): self
    {
        $failure = new self(message: "Migration {$version} failed.", previous: $previous);
        $failure->version = $version;

        return $failure;
    }
}
