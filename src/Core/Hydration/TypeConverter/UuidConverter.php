<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── UuidConverter ────────────────────────────────────────────────────

/**
 * Optionally validates the canonical hyphenated UUID shape in both directions.
 * Preserves the original case and accepts all versions.
 *
 * Preconditions: the application generates valid UUIDs (UUIDv7, for
 * example) before persist().
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\UuidConverter;
 * use KaririCode\ORM\Exception\ValueNotConvertibleException;
 *
 * $converter = new UuidConverter(strict: true);
 * assert($converter->toDb('01937a5e-9c3b-7f10-8a2d-4b1c6e0f9a11') !== null);
 *
 * try {
 *     $converter->toDb('order-17');
 * } catch (ValueNotConvertibleException $refused) {
 * }
 * assert(isset($refused));
 * ```
 *
 * References: SPEC-001 §14.
 *
 * @api
 */
final class UuidConverter implements TypeConverter
{
    public function __construct(private readonly bool $strict = false) {}

    private function validated(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!$this->strict) {
            return ScalarValue::string($value, 'uuid');
        }
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $value) !== 1) {
            throw \KaririCode\ORM\Exception\ValueNotConvertibleException::byType('uuid');
        }

        return $value;
    }

    #[\Override]
    public function toPHP(mixed $value): ?string
    {
        return $this->validated($value);
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        return $this->validated($value);
    }
}
