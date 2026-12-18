<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── MissingEntityAttributeException ──────────────────────────────────

/**
 * A class used as an entity without the #[Entity] attribute.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5201 (OrmCode::MissingEntityAttribute).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$metadata->get(Plain::class)` on a class without #[Entity] throws
 * on(Plain::class).
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MissingEntityAttributeException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MissingEntityAttribute, message: $message, previous: $previous);
    }

    public static function on(string $class): self
    {
        $failure = new self("{$class} must carry the #[Entity] attribute to be ORM-managed.");
        $failure->class = $class;

        return $failure;
    }
}
