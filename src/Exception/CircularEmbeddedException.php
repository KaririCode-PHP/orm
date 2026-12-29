<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── CircularEmbeddedException ────────────────────────────────────────

/**
 * An #[Embedded] chain that comes back to a class it started from.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5205 (OrmCode::CircularEmbedded).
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
 * use KaririCode\ORM\Exception\CircularEmbeddedException;
 *
 * final class Address {}
 *
 * // Reserved: the attribute reader does not raise it yet, so only its factory builds one.
 * try {
 *     throw CircularEmbeddedException::in(Address::class);
 * } catch (CircularEmbeddedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->class === Address::class);
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class CircularEmbeddedException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::CircularEmbedded, message: $message, previous: $previous);
    }

    public static function in(string $class): self
    {
        $failure = new self("Circular #[Embedded] reference detected in {$class}.");
        $failure->class = $class;

        return $failure;
    }
}
