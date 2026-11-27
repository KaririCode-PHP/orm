<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Configuration;

// ── SoftDeleteException ──────────────────────────────────────────────

/**
 * A soft-delete operation does not fit the entity mapping.
 *
 * Family: Contract\Exception\Configuration (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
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
