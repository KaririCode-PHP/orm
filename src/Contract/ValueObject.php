<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── ValueObject ──────────────────────────────────────────────────────

/**
 * Contract for domain value objects that map to one or more DB columns.
 *
 * Value objects are immutable by definition — all implementing classes MUST
 * declare their properties readonly (ARFA 1.3 §5.2).
 *
 * Single-column VOs (e.g. EmailAddress, Money.amount) implement this directly.
 * Multi-column VOs (e.g. Money{amount, currency}) use the #[Embedded] attribute
 * and the EmbeddedEntityMapper handles column splitting automatically.
 */
interface ValueObject
{
    /**
     * Compares value equality — identity is irrelevant for value objects.
     */
    public function equals(self $other): bool;

    /**
     * Returns the scalar representation for single-column mapping.
     *
     * For multi-column (Embedded) VOs, the ORM uses property introspection
     * instead — this method may throw UnsupportedOperationException.
     */
    public function toScalar(): string|int|float|bool|null;
}
