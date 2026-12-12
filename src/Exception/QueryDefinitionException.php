<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── QueryDefinitionException ─────────────────────────────────────────

/**
 * A query, bulk operation or repository call was given arguments the ORM
 * rejects: a bad identifier, order direction, chunk size or composite id.
 *
 * Family Validation; codes 5222–5229 and 5331.
 *
 * Preconditions: messages name the class or property involved, never the
 * rejected value.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$bulk->insert($rows, chunkSize: 0)` throws invalidChunkSize().
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §7, §12.
 *
 * @since 4.7.0
 *
 * @api
 */
final class QueryDefinitionException extends ValidationBase implements OrmException
{
    public static function invalidOrderDirection(string $direction): self
    {
        return new self(OrmCode::InvalidOrderDirection, 'Order direction must be ASC or DESC.');
    }

    public static function cursorRequiresOrderBy(): self
    {
        return new self(OrmCode::CursorRequiresOrderBy, 'Cursor pagination needs an ORDER BY (or explicit cursor columns).');
    }

    public static function bulkInsertNoColumns(string $class): self
    {
        return new self(OrmCode::BulkInsertNoColumns, "Bulk insert for {$class} has no insertable columns.");
    }

    public static function unknownProperty(string $class, string $property): self
    {
        return new self(OrmCode::UnknownProperty, "{$class} has no mapped property " . self::quote($property) . '.');
    }

    public static function upsertNoConflictColumns(string $class): self
    {
        return new self(OrmCode::UpsertNoConflictColumns, "Upsert for {$class} needs at least one conflict column.");
    }

    /** The rejected identifier is not echoed (E-047). */
    public static function invalidIdentifier(): self
    {
        return new self(OrmCode::InvalidIdentifier, 'Column identifiers must match [A-Za-z_][A-Za-z0-9_]* (optionally table-qualified).');
    }

    public static function compositeKeyNotSupported(string $operation, string $class): self
    {
        return new self(OrmCode::CompositeKeyNotSupported, "{$operation}() does not support composite-key entities ({$class}).");
    }

    public static function invalidCompositeId(string $class): self
    {
        return new self(OrmCode::InvalidCompositeId, "Composite-key entity {$class} needs an array id with every key column.");
    }

    /** The rejected value is not repeated in the message (E-047). */
    public static function invalidChunkSize(): self
    {
        return new self(OrmCode::InvalidChunkSize, 'chunkSize must be at least 1.');
    }
}
