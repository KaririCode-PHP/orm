<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── UnknownRelationException ─────────────────────────────────────────

/**
 * A relation name the entity does not declare.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5207 (OrmCode::UnknownRelation).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$relations->loadEager($posts, 'missing')` throws
 * named(Post::class, 'missing').
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownRelationException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The relation name the entity does not declare. */
    public private(set) string $name = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownRelation, message: $message, previous: $previous);
    }

    public static function named(string $class, string $name): self
    {
        $failure = new self("{$class} has no relation named '{$name}'.");
        $failure->class = $class;
        $failure->name = $name;

        return $failure;
    }
}
