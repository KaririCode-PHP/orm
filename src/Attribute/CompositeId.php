<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── CompositeId ──────────────────────────────────────────────────────

/**
 * Marks a property as part of a composite primary key.
 *
 * Apply #[CompositeId] to two or more properties. All marked properties
 * together form the entity's identity. The ORM serializes all composite
 * columns into a single string key for IdentityMap lookups.
 *
 * Column mapping options match those of #[Column]. When name is omitted
 * the property name is converted to snake_case.
 *
 * Usage:
 *
 *   #[Entity(table: 'order_items')]
 *   final class OrderItem
 *   {
 *       #[CompositeId]
 *       public readonly string $orderId;
 *
 *       #[CompositeId(name: 'product_id')]
 *       public readonly string $productId;
 *
 *       #[Column]
 *       public readonly int $quantity;
 *   }
 *
 * Limitation: composite PKs do not support identity/sequence strategies.
 * All composite columns must be application-assigned before persist.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final class CompositeId
{
    public function __construct(
        public readonly ?string $name       = null,
        public readonly string  $type       = 'string',
        public readonly bool    $nullable   = false,
        public readonly bool    $insertable = true,
    ) {}
}
