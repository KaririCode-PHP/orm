<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── TypeConverter ────────────────────────────────────────────────────

/**
 * Bidirectional converter between a PHP type and its DB scalar representation.
 *
 * toPHP : raw DB value → PHP value  (used during hydration)
 * toDb  : PHP value   → DB scalar   (used during persist / UPDATE)
 *
 * Converters must be pure — no side effects, no I/O.
 */
interface TypeConverter
{
    public function toPHP(mixed $value): mixed;

    public function toDb(mixed $value): mixed;
}
