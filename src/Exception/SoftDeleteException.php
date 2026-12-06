<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Configuration;

// ── SoftDeleteException ──────────────────────────────────────────────

/**
 * restore() or a soft-delete was asked of an entity that is not
 * #[SoftDeletable].
 *
 * Family Configuration; code 5253; 5251 and 5252 (entityAlreadyDeleted,
 * columnNotMapped) are reserved and not thrown by the ORM.
 *
 * Preconditions: messages name the class and column, never the id.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$session->restore($country)` on a class without #[SoftDeletable]
 * throws entityNotSoftDeletable().
 *
 * References: ADR-010; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @since 4.7.0
 */
final class SoftDeleteException extends \RuntimeException implements OrmException, Configuration
{
    public static function entityAlreadyDeleted(string $entityClass, mixed $id): self
    {
        return new self("The {$entityClass} entity is already soft-deleted.", 5251);
    }

    public static function columnNotMapped(string $entityClass, string $column): self
    {
        return new self("{$entityClass}: soft-delete column '{$column}' is not mapped.", 5252);
    }

    public static function entityNotSoftDeletable(string $entityClass): self
    {
        return new self("{$entityClass} is not #[SoftDeletable].", 5253);
    }
}
