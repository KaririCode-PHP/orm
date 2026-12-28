<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MissingTenantContextException ────────────────────────────────────

/**
 * A tenant-scoped query with no active tenant.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements TenancyException, one `catch`
 * for its block.
 * Family Runtime; code 5271 (OrmCode::MissingTenantContext).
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
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 * use KaririCode\ORM\Exception\MissingTenantContextException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * try {
 *     (new TenantContext())->require();
 * } catch (MissingTenantContextException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::MissingTenantContext->value);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MissingTenantContextException extends RuntimeBase implements TenancyException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MissingTenantContext, message: $message, previous: $previous);
    }

    public static function beforeRls(): self
    {
        return new self('No tenant is active; call Session::setTenant() before using RLS entities.');
    }
}
