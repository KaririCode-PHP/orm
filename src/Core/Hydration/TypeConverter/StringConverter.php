<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

use KaririCode\ORM\Exception\ValueNotConvertibleException;

// ── StringConverter ──────────────────────────────────────────────────

/**
 * TypeConverter for 'string', 'text', 'varchar' and 'char', and the
 * fallback for untyped properties: the value as a string both ways, arrays
 * and objects rejected (ValueNotConvertibleException).
 *
 * Preconditions: none; null stays null.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example: `(new StringConverter())->toPHP(12)  // '12'`
 *
 * References: SPEC-001 §14.
 *
 * @api
 */
final class StringConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'string') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'string') : null;
    }
}
