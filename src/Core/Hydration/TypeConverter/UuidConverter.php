<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── UuidConverter ────────────────────────────────────────────────────

/**
 * TypeConverter for 'uuid': passes the value as a string both ways, without
 * validating or normalizing it; PostgreSQL accepts it for uuid and varchar
 * columns.
 *
 * Preconditions: the application generates valid UUIDs (UUIDv7, for
 * example) before persist().
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example: `(new UuidConverter())->toDb('01937a5e-…')`
 *
 * References: SPEC-001 §14.
 *
 * @api
 */
final class UuidConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'uuid') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'uuid') : null;
    }
}
