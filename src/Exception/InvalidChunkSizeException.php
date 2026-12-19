<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── InvalidChunkSizeException ────────────────────────────────────────

/**
 * A chunk size below 1.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5331 (OrmCode::InvalidChunkSize).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$bulk->insert($orders, chunkSize: 0)` throws belowOne(),
 * `$repository->scan(0)` throws sizeBelowOne() and
 * `$repository->paginate(null, 0)` throws limitBelowOne().
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InvalidChunkSizeException extends ValidationBase implements QueryDefinitionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidChunkSize, message: $message, previous: $previous);
    }

    /** The rejected value is not repeated in the message (E-047). */
    public static function belowOne(): self
    {
        return new self('chunkSize must be at least 1.');
    }

    public static function sizeBelowOne(): self
    {
        return new self('size must be at least 1.');
    }

    public static function limitBelowOne(): self
    {
        return new self('limit must be at least 1.');
    }
}
