<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Query\Scope;

use KaririCode\ORM\Contract\QueryScope;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── ScopeRegistry ────────────────────────────────────────────────────

/**
 * The QueryScopes repositories apply, and the WHERE fragments they give for
 * an entity class.
 *
 * register() adds a scope at boot and mutates the registry; withoutScope()
 * returns a copy without one class of scope, which is how
 * AbstractRepository::withoutScope() serves an admin query without touching
 * the shared registry. fragmentsFor() returns, in registration order, the
 * non-null fragments of the scopes that apply to a class.
 *
 * Preconditions: register every scope before the first repository is built.
 *
 * Thread-safety: shared and read-only after boot; register() at runtime
 * would change every repository's queries.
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
 * final class CurrentYear implements QueryScope
 * {
 *     public function appliesTo(string $entityClass): bool { return true; }
 *
 *     public function apply(string $entityClass): SqlFragment
 *     {
 *         return SqlFragment::of('year = :year', ['year' => 2026]);
 *     }
 * }
 *
 * $scopes = new ScopeRegistry();
 * $scopes->register(new CurrentYear());
 *
 * assert($scopes->fragmentsFor('Invoice')[0]->sql === 'year = :year');
 * assert($scopes->withoutScope(CurrentYear::class)->fragmentsFor('Invoice') === []);
 * ```
 *
 * References: ADR-009; SPEC-001 §7.
 *
 * @api
 */
final class ScopeRegistry
{
    /** @var list<QueryScope> */
    private array $scopes;

    /** @param list<QueryScope> $scopes */
    public function __construct(array $scopes = [])
    {
        $this->scopes = $scopes;
    }

    public function register(QueryScope $scope): void
    {
        $this->scopes[] = $scope;
    }

    /**
     * Returns a new registry without scopes of the given class.
     *
     * @param class-string<QueryScope> $scopeClass
     */
    public function withoutScope(string $scopeClass): self
    {
        $filtered = array_values(
            array_filter($this->scopes, static fn(QueryScope $s) => !($s instanceof $scopeClass)),
        );
        return new self($filtered);
    }

    /**
     * Collects applicable WHERE fragments for a given entity class.
     *
     * @param  class-string $entityClass
     * @return list<SqlFragment>
     */
    public function fragmentsFor(string $entityClass): array
    {
        $fragments = [];
        foreach ($this->scopes as $scope) {
            if (!$scope->appliesTo($entityClass)) {
                continue;
            }
            $frag = $scope->apply($entityClass);
            if ($frag !== null) {
                $fragments[] = $frag;
            }
        }
        return $fragments;
    }
}
