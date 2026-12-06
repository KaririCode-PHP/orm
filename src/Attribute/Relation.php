<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Relation ─────────────────────────────────────────────────────────

/**
 * Declares a relation to another entity on the property that holds it:
 * has_one, has_many, belongs_to or many_to_many (the Relation::HAS_ONE …
 * constants).
 *
 * Loading is explicit: Session::loadRelations() and
 * AbstractRepository::withRelations() batch-load named relations with
 * RelationLoader::loadEager(), and RelationLoader::loadLazy() returns a lazy
 * ghost. foreignKey, ownerKey and the pivot names drive those queries.
 * fetch, cascade and the polymorphic options are copied into
 * RelationMetadata but nothing reads them yet.
 *
 * Preconditions: targetEntity is an entity class; many_to_many needs
 * pivotTable, pivotForeignKey and pivotRelatedKey. The camelCase spellings
 * hasOne, hasMany, belongsTo and belongsToMany are accepted as aliases.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     #[Relation(type: Relation::HAS_MANY, targetEntity: Comment::class, foreignKey: 'post_id')]
 *     public array $comments = [];
 *
 * References: SPEC-001 §8; QD-V433-COMPLIANCE (findings).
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
        public readonly string $fetch = 'lazy',
        public readonly array $cascade = [],
        public readonly ?string $pivotTable = null,
        public readonly ?string $pivotForeignKey = null,
        public readonly ?string $pivotRelatedKey = null,
        public readonly bool $polymorphic = false,
        public readonly ?string $morphType = null,
        public readonly ?string $morphClass = null,
    ) {}
}
