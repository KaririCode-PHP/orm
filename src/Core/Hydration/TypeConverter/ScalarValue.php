<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

use KaririCode\ORM\Exception\ValueNotConvertibleException;
use KaririCode\ORM\Exception\HydrationException;

// ── ScalarValue ──────────────────────────────────────────────────────

/**
 * Narrows a stored or bound value to a scalar before a converter casts it.
 *
 * PHP's casts accept arrays silently ((int) [1] is 1) and fail with an
 * Error on objects; given either, the converter throws HydrationException
 * 5215 instead, which ReadonlyHydrator reports with the entity and
 * property (5212).
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example: `(int) ScalarValue::scalar($row['age'], 'int')`
 *
 * References: Spec V4.3.3 E-047; SPEC-001 §14.
 *
 * @internal
 */
final class ScalarValue
{
    /** A scalar unchanged; anything else is refused. */
    public static function scalar(mixed $value, string $type): int|float|string|bool
    {
        if (is_scalar($value)) {
            return $value;
        }

        throw ValueNotConvertibleException::byType($type);
    }

    /** A scalar or a Stringable as a string; anything else is refused. */
    public static function string(mixed $value, string $type): string
    {
        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        throw ValueNotConvertibleException::byType($type);
    }
}
