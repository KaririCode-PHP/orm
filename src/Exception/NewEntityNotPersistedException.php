<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── NewEntityNotPersistedException ───────────────────────────────────

/**
 * A relation that holds a new entity neither persisted nor cascaded at flush.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5347 (OrmCode::NewEntityNotPersisted).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$session->flush()` with a new Author on Post::\$author and no
 * cascade: ['persist'] throws at(Post::class, 'author').
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class NewEntityNotPersistedException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::NewEntityNotPersisted, message: $message, previous: $previous);
    }

    public static function at(string $class, string $property): self
    {
        $failure = new self("{$class}::\${$property} holds a new entity that is neither persisted nor cascaded: persist it or add cascade: ['persist'].");
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}
