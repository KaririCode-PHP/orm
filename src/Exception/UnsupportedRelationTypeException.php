<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── UnsupportedRelationTypeException ─────────────────────────────────

/**
 * A #[Relation] type the ORM does not load.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5208 (OrmCode::UnsupportedRelationType).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$relations->loadEager($posts, 'tags')` on a relation of a type
 * the loader does not load throws named($type).
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnsupportedRelationTypeException extends ConfigurationBase implements MappingException
{
    /** The type the failure concerns. */
    public private(set) string $type = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnsupportedRelationType, message: $message, previous: $previous);
    }

    public static function named(string $type): self
    {
        $failure = new self("Relation type '{$type}' is not supported.");
        $failure->type = $type;

        return $failure;
    }
}
