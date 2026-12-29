<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── BoolConverter ────────────────────────────────────────────────────

/**
 * TypeConverter for 'bool' and 'boolean': reads PostgreSQL's 't' and 'f'
 * text and PHP booleans, casts anything else with (bool); writes a PHP
 * bool, which PDO binds as a boolean.
 *
 * Preconditions: none; null stays null both ways.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\BoolConverter;
 *
 * $converter = new BoolConverter();
 *
 * assert($converter->toPHP('f') === false && $converter->toPHP('t') === true);   // PostgreSQL text
 * assert($converter->toDb(1) === true);
 * ```
 *
 * References: SPEC-001 §14.
 *
 * @api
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
