<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── TypeConverter ────────────────────────────────────────────────────

/**
 * Two-way conversion between a PHP value and what the database stores, for
 * one TypeRegistry key: toPHP() on hydration, toDb() for snapshots,
 * INSERT and UPDATE bindings.
 *
 * Preconditions: pure functions; null maps to null both ways; failures throw
 * HydrationException without repeating the value (E-047).
 *
 * Thread-safety: converters are shared by every entity of a worker, so they
 * keep no state.
 *
 * Side effects: none.
 *
 * Example: `$types->register('ip', new IpAddressConverter());`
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
