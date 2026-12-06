<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Relation ─────────────────────────────────────────────────────────

/**
 * Declares a relationship between two entities.
 *
 * type values: 'has_one' | 'has_many' | 'belongs_to' | 'many_to_many'
 *
 * fetch strategy:
 *   'lazy'  — property initialized as a DeferredLoader; query runs on access
 *   'eager' — loaded with the parent entity via JOIN (respect N+1 tradeoffs)
 *
 * cascade: propagates persist/remove operations to the related entity.
 *
 * Polymorphic relations set morphType (discriminator column) and morphClass
 * (PHP FQCN column). The RelationLoader resolves the concrete class at
 * hydration time via the MorphClassRegistry.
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
