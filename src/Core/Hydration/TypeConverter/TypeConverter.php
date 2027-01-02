<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── TypeConverter ────────────────────────────────────────────────────

/**
 * Two-way conversion between a PHP value and what the database stores, for
 * one TypeRegistry key: toPHP() on hydration, toDb() for snapshots,
 * INSERT and UPDATE bindings.
 *
 * Preconditions: pure functions; null maps to null both ways; toDb() gives a
 * scalar, because the unit of work keeps the result as its snapshot and would
 * not see an object change in it; failures throw HydrationException without
 * repeating the value (E-047).
 *
 * Thread-safety: converters are shared by every entity of a worker, so they
 * keep no state.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\TypeConverter;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 *
 * final class CentsConverter implements TypeConverter
 * {
 *     public function toPHP(mixed $value): ?float
 *     {
 *         return $value === null ? null : $value / 100;
 *     }
 *
 *     public function toDb(mixed $value): ?int
 *     {
 *         return $value === null ? null : (int) round($value * 100);
 *     }
 * }
 *
 * $types = new TypeRegistry();
 * $types->register('cents', new CentsConverter());   // then: #[Column(type: 'cents')]
 *
 * assert($types->get('cents')->toDb(19.99) === 1999);
 * ```
 *
 * References: ADR-005; SPEC-001 §14.
 *
 * @api
 */
interface TypeConverter
{
    public function toPHP(mixed $value): mixed;

    public function toDb(mixed $value): mixed;
}
