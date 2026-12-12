<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── TenancyException ─────────────────────────────────────────────────

/**
 * Tenant isolation could not be applied: no tenant is active for a
 * tenant-scoped read, or the strategy failed to activate the tenant.
 *
 * Family Runtime; codes 5271–5272.
 *
 * Preconditions: neither message echoes the tenant id; rlsActivationFailed()
 * chains the driver error as previous.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: reading an #[Entity(rlsEnabled: true)] entity before `setTenant()`
 * throws missingTenantContext().
 *
 * References: ADR-007; Spec V4.3.3 §8.4, E-047.
 *
 * @since 4.7.0
 *
 * @api
 */
final class TenancyException extends RuntimeBase implements OrmException
{
    public static function missingTenantContext(): self
    {
        return new self(OrmCode::MissingTenantContext, 'No tenant is active; call Session::setTenant() before using RLS entities.');
    }

    /** The tenant identifier is not echoed (E-047). */
    public static function rlsActivationFailed(string $tenantId, string $error, ?\Throwable $previous = null): self
    {
        return new self(errorCode: OrmCode::RlsActivationFailed, message: 'Row-level-security tenant activation failed.', previous: $previous);
    }
}
