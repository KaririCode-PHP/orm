<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── CompositeId ──────────────────────────────────────────────────────

/**
 * Marks one column of a composite primary key; the marked properties
 * together, in declaration order, are the entity's identity.
 *
 * The identity is an array of column => value: IdentityMap and the cache
 * key it by serialize(), and every WHERE on the key binds all of its
 * columns. name defaults to the property name in snake_case and type to
 * 'string' (not inferred from the PHP type, unlike #[Column]).
 *
 * Preconditions: two or more properties carry it and no property carries
 * #[Id]. The values are assigned by the application before persist(): a
 * composite key has no identity or sequence strategy, and its columns are
 * never updated.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     #[CompositeId] public readonly string $orderId;
 *     #[CompositeId(name: 'product_id')] public readonly string $productId;
 *
 * References: ADR-001; SPEC-001 §3.1.
 *
 * @api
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
