<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

use KaririCode\ORM\Core\Relation\RelationLoadMode;

// ── RelationMetadata ─────────────────────────────────────────────────

/**
 * One #[Relation] property: type, target class, keys and pivot names, as
 * RelationLoader and AbstractRepository::withRelations() use them, with the
 * fetch mode RelationLoader applies and the cascade the unit of work
 * applies.
 *
 * Preconditions: built by AttributeReader.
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
 * use KaririCode\ORM\Core\Relation\RelationLoadMode;
 *
 * #[Entity(table: 'authors')]
 * final class Author implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 * #[Entity(table: 'posts')]
 * final class Post implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Relation(type: Relation::BELONGS_TO, targetEntity: Author::class)]
 *     public ?Author $author = null;
 * }
 *
 * $relation = (new AttributeReader())->read(Post::class)->relations[0];
 *
 * assert($relation->targetEntity === Author::class && $relation->foreignKey === 'author_id');
 * assert($relation->fetch === RelationLoadMode::LAZY);
 * ```
 *
 * References: ADR-018; SPEC-001 §8.
 *
 * @api
 */
final class RelationMetadata
{
    /**
     * @param class-string<\KaririCode\ORM\Contract\Entity> $targetEntity
     * @param list<'persist'|'remove'> $cascade
     */
    public function __construct(
        public readonly string  $propertyName,
        public readonly string  $type,
        public readonly string  $targetEntity,
        public readonly string  $foreignKey,
        public readonly string  $ownerKey,
        public readonly RelationLoadMode $fetch,
        public readonly array   $cascade,
        public readonly ?string $pivotTable,
        public readonly ?string $pivotForeignKey,
        public readonly ?string $pivotRelatedKey,
        public readonly bool    $polymorphic,
        public readonly ?string $morphType,
        public readonly ?string $morphClass,
    ) {}
}
