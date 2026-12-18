<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── EntityClassNotFoundException ─────────────────────────────────────

/**
 * A repository asked for an entity class that does not exist.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements RepositoryException, one
 * `catch` for its block.
 * Family Configuration; code 5311 (OrmCode::EntityClassNotFound).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$session->getRepository('App\\Missing')` throws
 * named('App\\Missing').
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class EntityClassNotFoundException extends ConfigurationBase implements RepositoryException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::EntityClassNotFound, message: $message, previous: $previous);
    }

    public static function named(string $class): self
    {
        $failure = new self("Entity class {$class} does not exist.");
        $failure->class = $class;

        return $failure;
    }
}
