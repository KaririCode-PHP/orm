<?php

declare(strict_types=1);

namespace KaririCode\ORM\Identity;

use KaririCode\ORM\Contract\Entity;

// ── IdentityMap ──────────────────────────────────────────────────────

/**
 * Per-request cache of all loaded entities, keyed by class + primary key.
 *
 * Guarantees that the same entity row is represented by exactly one PHP
 * object per request cycle — the Identity Map pattern (Fowler PoEAA §195).
 *
 * In Swoole / RoadRunner / FrankenPHP workers, call reset() at the start
 * of each request cycle (via Session::resetForRequest()) to avoid
 * serving stale data from a previous request's map.
 *
 * Implementation deliberately avoids WeakMap: entity lifetimes must be
 * explicitly controlled by the ORM, not the GC, to ensure UoW correctness.
 */
final class IdentityMap
{
    /**
     * Structure: [ class-string => [ serialized-id => Entity ] ]
     *
     * @var array<class-string, array<string, Entity>>
     */
    private array $map = [];

    // ── Write ────────────────────────────────────────────────────────────

    public function store(string $class, mixed $id, Entity $entity): void
    {
        $this->map[$class][$this->key($id)] = $entity;
    }

    // ── Read ─────────────────────────────────────────────────────────────

    public function get(string $class, mixed $id): ?Entity
    {
        return $this->map[$class][$this->key($id)] ?? null;
    }

    public function has(string $class, mixed $id): bool
    {
        return isset($this->map[$class][$this->key($id)]);
    }

    // ── Remove ───────────────────────────────────────────────────────────

    public function remove(string $class, mixed $id): void
    {
        unset($this->map[$class][$this->key($id)]);
    }

    // ── Lifecycle ────────────────────────────────────────────────────────

    /**
     * Clears the entire map — call at the start of each request cycle.
     *
     * Does not close connections or reset UoW — those are separate concerns.
     */
    public function reset(): void
    {
        $this->map = [];
    }

    /** Returns the total number of tracked entities (useful for diagnostics). */
    public function size(): int
    {
        $count = 0;
        foreach ($this->map as $entities) {
            $count += count($entities);
        }
        return $count;
    }

    // ── Private ──────────────────────────────────────────────────────────

    private function key(mixed $id): string
    {
        return is_scalar($id) ? (string) $id : serialize($id);
    }
}
