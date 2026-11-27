<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── TenancyException ─────────────────────────────────────────────────

/**
 * Tenant isolation could not be established; the operation fails closed.
 *
 * Family: Contract\Exception\Runtime (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class TenancyException extends \RuntimeException implements OrmException, Runtime
{
    public static function missingTenantContext(): self
    {
        return new self('No tenant is active; call Session::setTenant() before using RLS entities.', 5271);
    }

    /** The tenant identifier is not echoed (E-047). */
    public static function rlsActivationFailed(string $tenantId, string $error, ?\Throwable $previous = null): self
    {
        return new self('Row-level-security tenant activation failed.', 5272, $previous);
    }
}
