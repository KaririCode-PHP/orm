<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Embedded ─────────────────────────────────────────────────────────

/**
 * Maps an object held by a property to columns of the parent table, one per
 * property of the object's class, named "{prefix}{property}".
 *
 * ReadonlyHydrator builds the object without calling its constructor and
 * converts each column by the property's PHP type; INSERT writes the
 * columns and UPDATE writes those whose value changed. A nullable embedded
 * object is stored as NULL columns and read back as null.
 *
 * Preconditions: the class's non-static, non-virtual properties map one to
 * one to columns; ValueObject is the intended contract but is not checked.
 * SchemaComparator and EntityGenerator do not see embedded columns: the
 * migration adds them by hand.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     #[Embedded(class: Money::class, prefix: 'price_')]  // price_amount, price_currency
 *     public Money $price;
 *
 * References: ADR-005; SPEC-001 §3.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Embedded
{
    /** @param class-string $class */
    public function __construct(
        public readonly string $class,
        public readonly string $prefix = '',
        public readonly bool $nullable = false,
    ) {}
}
