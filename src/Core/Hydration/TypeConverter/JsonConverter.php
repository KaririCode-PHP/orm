<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── JsonConverter ────────────────────────────────────────────────────

/**
 * TypeConverter for 'json', 'jsonb' and 'array': json_encode() on write
 * (unescaped Unicode) and json_decode() into associative arrays on read,
 * both with JSON_THROW_ON_ERROR.
 *
 * Preconditions: JSON objects come back as arrays, not stdClass or the
 * object that was written; map typed objects with #[Embedded] or a
 * converter of your own.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\JsonConverter;
 *
 * $converter = new JsonConverter();
 * $stored = $converter->toDb(['tags' => ['urgent'], 'city' => 'Fortaleza']);
 *
 * assert($stored === '{"tags":["urgent"],"city":"Fortaleza"}');
 * assert($converter->toPHP($stored)['tags'] === ['urgent']);
 * ```
 *
 * References: SPEC-001 §14.
 *
 * @api
 */
final class JsonConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        return json_decode(json: ScalarValue::string($value, 'json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
