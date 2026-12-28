<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\ORM\Core\Query\SqlFragment;

// ── QueryScope ───────────────────────────────────────────────────────

/**
 * A reusable WHERE condition that AbstractRepository adds to the queries of
 * the entity classes it applies to, through a ScopeRegistry.
 *
 * Scopes are appended after the soft-delete and tenant conditions, which
 * AbstractRepository adds itself, and before the caller's Specification; a
 * repository can drop one with withoutScope(). find() by id does not apply
 * scopes. The ORM ships no scope implementation.
 *
 * Preconditions: apply() returns a fragment with bound values only, or null
 * to add nothing; placeholder names must not clash with other conditions.
 *
 * Thread-safety: implementations should be stateless; one registry serves
 * every repository.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\QueryScope;
 * use KaririCode\ORM\Core\Query\Scope\ScopeRegistry;
 * use KaririCode\ORM\Core\Query\SqlFragment;
 *
 * final class PublishedOnly implements QueryScope
 * {
 *     public function appliesTo(string $entityClass): bool
 *     {
 *         return $entityClass === 'Article';
 *     }
 *
 *     public function apply(string $entityClass): ?SqlFragment
 *     {
 *         return SqlFragment::of('status = :scope_status', ['scope_status' => 'published']);
 *     }
 * }
 *
 * $scopes = new ScopeRegistry([new PublishedOnly()]);
 *
 * assert($scopes->fragmentsFor('Article')[0]->bindings === ['scope_status' => 'published']);
 * assert($scopes->fragmentsFor('Author') === []);
 * ```
 *
 * References: ADR-009; SPEC-001 §7.
 *
 * @api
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
