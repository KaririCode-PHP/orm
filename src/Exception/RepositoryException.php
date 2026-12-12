<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── RepositoryException ──────────────────────────────────────────────

/**
 * No repository could be made for an entity class: the class does not exist,
 * or the configured repository does not extend AbstractRepository.
 *
 * Family Configuration; codes 5311–5312.
 *
 * Preconditions: messages name classes only.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$session->getRepository('App\\Missing')` throws
 * entityClassNotFound().
 *
 * References: ADR-003; Spec V4.3.3 §8.4; SPEC-001 §5.
 *
 * @since 4.7.0
 *
 * @api
 */
final class RepositoryException extends ConfigurationBase implements OrmException
{
    public static function entityClassNotFound(string $class): self
    {
        return new self(OrmCode::EntityClassNotFound, "Entity class {$class} does not exist.");
    }

    public static function invalidRepositoryClass(string $class): self
    {
        return new self(OrmCode::InvalidRepositoryClass, "{$class} must extend AbstractRepository.");
    }
}
