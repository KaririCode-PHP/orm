<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── NotAnEntityException ─────────────────────────────────────────────

/**
 * A class with #[Entity] that does not implement the Entity contract.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5210 (OrmCode::NotAnEntity).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$metadata->get(Plain::class)` on a class with #[Entity] that does
 * not implement Entity throws on(Plain::class).
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class NotAnEntityException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::NotAnEntity, message: $message, previous: $previous);
    }

    /** #[Entity] on a class that does not implement KaririCode\ORM\Contract\Entity. */
    public static function on(string $class): self
    {
        $failure = new self("{$class} has #[Entity] but does not implement KaririCode\\ORM\\Contract\\Entity.");
        $failure->class = $class;

        return $failure;
    }
}
