<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── IntConverter ─────────────────────────────────────────────────────

/**
 * TypeConverter for 'int', 'integer', 'bigint' and 'smallint': casts
 * scalars to int both ways and rejects arrays and objects (HydrationException
 * 5215).
 *
 * Preconditions: values beyond PHP_INT_MAX do not fit; keep such columns as
 * 'decimal' strings.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\IntConverter;
 *
 * $converter = new IntConverter();
 *
 * assert($converter->toPHP('42') === 42 && $converter->toPHP(null) === null);
 * ```
 *
 * References: SPEC-001 §14.
 *
 * @api
 */
final class IntConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?int
    {
        return $value !== null ? (int) ScalarValue::scalar($value, 'int') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?int
    {
        return $value !== null ? (int) ScalarValue::scalar($value, 'int') : null;
    }
}
