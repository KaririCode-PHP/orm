<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Configuration;

// ── MappingException ─────────────────────────────────────────────────

/**
 * Entity mapping is invalid (found when metadata is read).
 *
 * Family: Contract\Exception\Configuration (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class MappingException extends \RuntimeException implements OrmException, Configuration
{
    public static function missingEntityAttribute(string $class): self
    {
        return new self("{$class} must carry the #[Entity] attribute to be ORM-managed.", 5201);
    }

    public static function missingIdProperty(string $class): self
    {
        return new self("{$class} has no #[Id] property.", 5202);
    }

    public static function ambiguousId(string $class): self
    {
        return new self("{$class} declares more than one #[Id]; use #[CompositeId] for composite keys.", 5203);
    }

    public static function tableNotIntrospectable(string $schema, string $table): self
    {
        return new self("Table '{$schema}.{$table}' was not found in information_schema or has no columns.", 5204);
    }

    public static function circularEmbedded(string $class): self
    {
        return new self("Circular #[Embedded] reference detected in {$class}.", 5205);
    }

    public static function invalidDiscriminatorMap(string $class, string $key): self
    {
        return new self("Discriminator map of {$class} has an invalid entry '{$key}'.", 5206);
    }

    public static function unknownRelation(string $class, string $name): self
    {
        return new self("{$class} has no relation named '{$name}'.", 5207);
    }

    public static function unsupportedRelationType(string $type): self
    {
        return new self("Relation type '{$type}' is not supported.", 5208);
    }

    /** #[Entity] on a class that does not implement KaririCode\ORM\Contract\Entity. */
    public static function notAnEntity(string $class): self
    {
        return new self("{$class} has #[Entity] but does not implement KaririCode\\ORM\\Contract\\Entity.", 5210);
    }

    public static function softDeleteColumnNotMapped(string $class, string $column): self
    {
        return new self("{$class}: soft-delete column '{$column}' has no #[Column] mapping.", 5209);
    }
}
