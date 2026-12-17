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
 * Example: `$meta->relations['comments']->targetEntity  // Comment::class`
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
