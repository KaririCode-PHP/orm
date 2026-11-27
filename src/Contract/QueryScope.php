<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\ORM\Query\SqlFragment;

// ── QueryScope ───────────────────────────────────────────────────────

/**
 * Applies a reusable WHERE condition to every query for a given entity class.
 *
 * Replaces hardcoded soft-delete and tenant WHERE injection in AbstractRepository.
 * Register scopes via ScopeRegistry at bootstrap. AbstractRepository resolves
 * applicable scopes before building each query, making them composable and
 * testable in isolation (ADR-ORM-015 §2).
 *
 * Built-in implementations:
 *   - SoftDeleteScope  : appends WHERE deleted_at IS NULL
 *   - TenantWhereScope : appends WHERE tenant_id = :tenantId (MySQL/SQLite)
 *
 * Custom scope example:
 *
 *   final class ActiveOnlyScope implements QueryScope
 *   {
 *       public function appliesTo(string $entityClass): bool
 *       {
 *           return is_a($entityClass, HasStatus::class, allow_string: true);
 *       }
 *
 *       public function apply(string $entityClass): ?SqlFragment
 *       {
 *           return new SqlFragment('status = :scope_status', ['scope_status' => 'active']);
 *       }
 *   }
 */
interface QueryScope
{
    /**
     * Returns true when this scope should be applied to queries for $entityClass.
     *
     * @param class-string $entityClass
     */
    public function appliesTo(string $entityClass): bool;

    /**
     * Returns a SqlFragment to AND-append to every query for this entity class,
     * or null to skip (e.g. when the required context is unavailable).
     *
     * @param class-string $entityClass
     */
    public function apply(string $entityClass): ?SqlFragment;
}
