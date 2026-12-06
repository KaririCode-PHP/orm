<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

// ── RelationMetadata ─────────────────────────────────────────────────

/**
 * Immutable descriptor for a single #[Relation]-mapped property.
 *
 * Consumed by RelationLoader to resolve eager/lazy loading strategies
 * and by AbstractRepository::withRelations() for batch relation loading.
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
        public readonly string  $fetch,
        public readonly array   $cascade,
        public readonly ?string $pivotTable,
        public readonly ?string $pivotForeignKey,
        public readonly ?string $pivotRelatedKey,
        public readonly bool    $polymorphic,
        public readonly ?string $morphType,
        public readonly ?string $morphClass,
    ) {}
}
