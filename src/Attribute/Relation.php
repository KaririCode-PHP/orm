<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

use KaririCode\ORM\Core\Relation\RelationLoadMode;

// ── Relation ─────────────────────────────────────────────────────────

/**
 * Declares a relation to another entity on the property that holds it:
 * has_one, has_many, belongs_to or many_to_many (the Relation::HAS_ONE …
 * constants).
 *
 * fetch decides when it loads (RelationLoadMode or its value): eager, with
 * the entity that holds it, in batch; lazy (the default), on first use, as
 * a ghost of a belongs_to target or a LazyCollection of a to-many when the
 * property's type accepts one. Session::loadRelations() and
 * AbstractRepository::withRelations() batch-load named relations on
 * request. foreignKey, ownerKey and the pivot names drive those queries.
 * cascade: ['persist', 'remove'] carries persist() and remove() to the
 * related entities (SPEC-001 §8.4).
 *
 * Preconditions: targetEntity is an entity class; many_to_many needs
 * pivotTable, pivotForeignKey and pivotRelatedKey; fetch is 'eager' or
 * 'lazy' and cascade holds only 'persist' and 'remove' (MappingException
 * 5346 otherwise). The camelCase spellings hasOne, hasMany, belongsTo and
 * belongsToMany are accepted as aliases.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\Relation;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'comments')]
 * final class Comment implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 * #[Entity(table: 'posts')]
 * final class Post implements EntityContract
 * {
 *     #[Id] public int $id;
 *
 *     #[Relation(type: Relation::HAS_MANY, targetEntity: Comment::class, foreignKey: 'post_id')]
 *     public iterable $comments = [];
 * }
 *
 * $relation = (new AttributeReader())->read(Post::class)->relations[0];
 *
 * assert($relation->propertyName === 'comments' && $relation->foreignKey === 'post_id');
 * ```
 *
 * References: ADR-018; SPEC-001 §8.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Relation
{
    public const HAS_ONE     = 'has_one';
    public const HAS_MANY    = 'has_many';
    public const BELONGS_TO  = 'belongs_to';
    public const MANY_TO_MANY = 'many_to_many';

    /**
     * @param class-string<\KaririCode\ORM\Contract\Entity> $targetEntity
     * @param list<'persist'|'remove'> $cascade
     */
    public function __construct(
        public readonly string $type,
        public readonly string $targetEntity,
        public readonly string $foreignKey = '',
        public readonly string $ownerKey = 'id',
        public readonly RelationLoadMode|string $fetch = RelationLoadMode::LAZY,
        public readonly array $cascade = [],
        public readonly ?string $pivotTable = null,
        public readonly ?string $pivotForeignKey = null,
        public readonly ?string $pivotRelatedKey = null,
        public readonly bool $polymorphic = false,
        public readonly ?string $morphType = null,
        public readonly ?string $morphClass = null,
    ) {}
}
