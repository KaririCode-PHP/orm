<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── CacheableTenantScopedException ───────────────────────────────────

/**
 * A tenant-scoped entity marked #[Cacheable].
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5344 (OrmCode::CacheableTenantScoped).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$metadata->get(Invoice::class)` on an entity with rlsEnabled and
 * #[Cacheable] throws on(Invoice::class).
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class CacheableTenantScopedException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::CacheableTenantScoped, message: $message, previous: $previous);
    }

    public static function on(string $class): self
    {
        $failure = new self("{$class} is tenant-scoped (rlsEnabled), so it cannot be #[Cacheable].");
        $failure->class = $class;

        return $failure;
    }
}
