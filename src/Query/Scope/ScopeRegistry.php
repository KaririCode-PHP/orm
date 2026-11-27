<?php

declare(strict_types=1);

namespace KaririCode\ORM\Query\Scope;

use KaririCode\ORM\Contract\QueryScope;
use KaririCode\ORM\Query\SqlFragment;

// ── ScopeRegistry ────────────────────────────────────────────────────

/**
 * Holds all registered QueryScope instances and resolves which apply per entity.
 *
 * Scopes are registered once at bootstrap via register() (mutable — called
 * before any repository is created). Once repositories are active, scopes
 * are only removed per-query via withoutScope() which returns a new instance
 * without mutating the shared registry.
 *
 * Design: register() is intentionally mutable (builder-phase convenience),
 * while withoutScope() is intentionally immutable (runtime safety). This
 * split mirrors the bootstrap-vs-runtime lifecycle of the ORM.
 *
 * ADR-ORM-015 §3: ScopeRegistry is injected into AbstractRepository. Repositories
 * may call withoutScope() to return a scoped-down clone for admin queries.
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
