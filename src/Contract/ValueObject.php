<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── ValueObject ──────────────────────────────────────────────────────

/**
 * Contract for domain value objects: equality by value and a scalar form.
 *
 * The ORM calls neither method. An object of several columns is mapped with
 * #[Embedded], which ReadonlyHydrator splits by property; equality in dirty
 * detection comes from a ValueObjectComparator on the column.
 *
 * Preconditions: implementations are immutable (readonly properties);
 * toScalar() may throw for multi-column objects.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\ValueObject;
 *
 * final readonly class Money implements ValueObject
 * {
 *     public function __construct(public int $cents, public string $currency) {}
 *
 *     public function equals(ValueObject $other): bool
 *     {
 *         return $other instanceof self && $this->toScalar() === $other->toScalar();
 *     }
 *
 *     public function toScalar(): string
 *     {
 *         return "{$this->cents} {$this->currency}";
 *     }
 * }
 *
 * assert((new Money(1999, 'BRL'))->equals(new Money(1999, 'BRL')));
 * assert(!(new Money(1999, 'BRL'))->equals(new Money(1999, 'USD')));
 * ```
 *
 * References: ARFA 1.3; SPEC-001 §3.1, §4.2.
 *
 * @api
 */
interface ValueObject
{
    /**
     * Compares value equality — identity is irrelevant for value objects.
     */
    public function equals(self $other): bool;

    /**
     * The value as one scalar, for single-column mapping.
     *
     * For multi-column (Embedded) VOs, the ORM uses property introspection
     * instead — this method may throw UnsupportedOperationException.
     */
    public function toScalar(): string|int|float|bool|null;
}
