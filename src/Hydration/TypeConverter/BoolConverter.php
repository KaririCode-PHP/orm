<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── BoolConverter ────────────────────────────────────────────────────

/**
 * Handles PostgreSQL's 't'/'f' string representation returned by PDO.
 */
final class BoolConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }
        // PostgreSQL returns 't'/'f' strings via PDO FETCH_ASSOC
        if ($value === 't' || $value === true) {
            return true;
        }
        if ($value === 'f' || $value === false) {
            return false;
        }
        return (bool) $value;
    }

    #[\Override]
    public function toDb(mixed $value): ?bool
    {
        return $value !== null ? (bool) $value : null;
    }
}
