<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── MappingException ─────────────────────────────────────────────────

/**
 * Entity mapping is invalid, found when AttributeReader reads a class, when
 * RelationLoader resolves a relation, when EntityGenerator introspects a
 * table, when a row names a class its discriminator map lacks, or when a
 * sequence id is asked of a database without sequences.
 *
 * Family Configuration; codes 5201–5204, 5206–5210 and 5341–5351; 5205
 * and 5209 (circularEmbedded, softDeleteColumnNotMapped) are reserved and
 * not thrown by the ORM.
 *
 * Preconditions: messages name classes, tables and attribute keys from the
 * mapping, not request data.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: a class with #[Entity] and no #[Id] throws missingIdProperty() on
 * first use.
 *
 * References: ADR-001; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @since 4.7.0
 *
 * @api
 */
final class MappingException extends ConfigurationBase implements OrmException
{
    public static function missingEntityAttribute(string $class): self
    {
        return new self(OrmCode::MissingEntityAttribute, "{$class} must carry the #[Entity] attribute to be ORM-managed.");
    }

    public static function missingIdProperty(string $class): self
    {
        return new self(OrmCode::MissingIdProperty, "{$class} has no #[Id] property.");
    }

    public static function ambiguousId(string $class): self
    {
        return new self(OrmCode::AmbiguousId, "{$class} declares more than one #[Id]; use #[CompositeId] for composite keys.");
    }

    public static function tableNotIntrospectable(string $schema, string $table): self
    {
        return new self(OrmCode::TableNotIntrospectable, "Table '{$schema}.{$table}' was not found in information_schema or has no columns.");
    }

    public static function circularEmbedded(string $class): self
    {
        return new self(OrmCode::CircularEmbedded, "Circular #[Embedded] reference detected in {$class}.");
    }

    public static function invalidDiscriminatorMap(string $class, string $key): self
    {
        return new self(OrmCode::InvalidDiscriminatorMap, "The discriminator map of {$class} is invalid at '{$key}': each entry names the root or one of its subclasses, and each concrete class of the hierarchy has one.");
    }

    public static function unknownRelation(string $class, string $name): self
    {
        return new self(OrmCode::UnknownRelation, "{$class} has no relation named '{$name}'.");
    }

    public static function unsupportedRelationType(string $type): self
    {
        return new self(OrmCode::UnsupportedRelationType, "Relation type '{$type}' is not supported.");
    }

    /** #[Entity] on a class that does not implement KaririCode\ORM\Contract\Entity. */
    public static function notAnEntity(string $class): self
    {
        return new self(OrmCode::NotAnEntity, "{$class} has #[Entity] but does not implement KaririCode\\ORM\\Contract\\Entity.");
    }

    public static function softDeleteColumnNotMapped(string $class, string $column): self
    {
        return new self(OrmCode::SoftDeleteColumnNotMapped, "{$class}: soft-delete column '{$column}' has no #[Column] mapping.");
    }

    /** The rejected strategy is not repeated in the message (E-047). */
    public static function unknownIdStrategy(string $class): self
    {
        return new self(OrmCode::UnknownIdStrategy, "{$class}: the #[Id] strategy must be 'assigned', 'identity' or 'sequence'.");
    }

    public static function sequenceNotSupported(string $class, string $driver): self
    {
        return new self(OrmCode::SequenceNotSupported, "{$class} takes its id from a sequence, and the {$driver} driver has no sequences.");
    }

    public static function invalidAllocationSize(string $class): self
    {
        return new self(OrmCode::InvalidAllocationSize, "{$class}: the #[Id] allocationSize must be at least 1.");
    }

    public static function cacheableTenantScoped(string $class): self
    {
        return new self(OrmCode::CacheableTenantScoped, "{$class} is tenant-scoped (rlsEnabled), so it cannot be #[Cacheable].");
    }

    /** The column is a name from the mapping, not request data. */
    public static function unknownIndexColumn(string $class, string $column): self
    {
        return new self(OrmCode::UnknownIndexColumn, "{$class}: #[Index] names column '{$column}', which is not mapped.");
    }

    /** The stored type comes from a row: it is not repeated in the message (E-047). */
    public static function unknownMorphType(): self
    {
        return new self(OrmCode::UnknownMorphType, 'A polymorphic relation names a type that is neither in the morph map nor an entity class.');
    }

    public static function newEntityNotPersisted(string $class, string $property): self
    {
        return new self(OrmCode::NewEntityNotPersisted, "{$class}::\${$property} holds a new entity that is neither persisted nor cascaded: persist it or add cascade: ['persist'].");
    }

    /** The value comes from a row: it is not repeated in the message (E-047). */
    public static function unknownDiscriminatorValue(string $class, string $column): self
    {
        return new self(OrmCode::UnknownDiscriminatorValue, "A row of {$class}'s table has a {$column} value its discriminator map lacks.");
    }

    public static function inheritedPrivateProperty(string $class, string $property): self
    {
        return new self(OrmCode::InheritedPrivateProperty, "{$class} is a single-table subclass of a class whose mapped property \${$property} is private, which reflection hides from subclasses: declare it protected or public.");
    }

    public static function rootOnlyAttribute(string $class, string $attribute): self
    {
        return new self(OrmCode::RootOnlyAttribute, "{$class} declares #[{$attribute}], which only the root of its single-table hierarchy may declare.");
    }

    /** The rejected option is not repeated in the message (E-047). */
    public static function invalidRelationOption(string $class, string $property): self
    {
        return new self(OrmCode::InvalidRelationOption, "{$class}::\${$property}: #[Relation] fetch must be 'eager' or 'lazy', cascade only 'persist' and 'remove', and a polymorphic relation needs morphType.");
    }
}
