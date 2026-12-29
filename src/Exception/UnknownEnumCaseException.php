<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── UnknownEnumCaseException ─────────────────────────────────────────

/**
 * A stored value that matches no case of the property's enum.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements HydrationException, one
 * `catch` for its block.
 * Family Runtime; code 5214 (OrmCode::UnknownEnumCase).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\EnumConverter;
 * use KaririCode\ORM\Exception\UnknownEnumCaseException;
 *
 * enum Status: string
 * {
 *     case Paid = 'paid';
 * }
 *
 * try {
 *     (new EnumConverter(Status::class))->toPHP('refunded');
 * } catch (UnknownEnumCaseException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->enumClass === Status::class);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownEnumCaseException extends RuntimeBase implements HydrationException
{
    /** The enum whose cases the stored value matches none of. */
    public private(set) string $enumClass = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownEnumCase, message: $message, previous: $previous);
    }

    public static function of(string $enumClass): self
    {
        $failure = new self("The stored value matches no case of {$enumClass}.");
        $failure->enumClass = $enumClass;

        return $failure;
    }
}
