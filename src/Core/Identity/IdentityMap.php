<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Identity;

use KaririCode\ORM\Exception\MissingTenantContextException;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Contract\Entity;

// ── IdentityMap ──────────────────────────────────────────────────────

/**
 * Per-request map of loaded entities by class and identity, so one row is
 * one object: the Identity Map pattern.
 *
 * A scalar id is keyed by its string form and a composite one (an array) by
 * serialize(). Repositories answer find() from it before querying, and the
 * unit of work registers inserted entities and drops deleted ones. It holds
 * strong references, so entities live until reset(), not until the garbage
 * collector decides.
 *
 * Preconditions: callers pass the class and identity ClassMetadata gives;
 * two spellings of one id ("7" and 7) are the same key.
 *
 * Thread-safety: request-scoped state; in Swoole, RoadRunner or FrankenPHP
 * call Session::resetForRequest() at the start of each request.
 *
 * Side effects: none outside the map.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 *
 * $map = new IdentityMap();
 * $user = new class implements EntityContract {};
 * $map->store('User', 7, $user);
 *
 * assert($map->get('User', '7') === $user);   // one row, one object
 *
 * $map->reset();
 * assert($map->size() === 0);
 * ```
 *
 * References: Fowler, PoEAA, Identity Map; SPEC-001 §5.
 *
 * @api
 */
final class IdentityMap
{
    public function __construct(public readonly ?\KaririCode\ORM\Core\Logging\OrmTelemetry $telemetry = null) {}

    /**
     * Structure: [ class-string => [ serialized-id => Entity ] ]
     *
     * @var array<string, array<string, Entity>>
     */
    private array $map = [];
    private ?TenantContext $context = null;
    private ?string $owner = null;
    public private(set) int $generation = 0;

    public function assertCurrent(int $generation): void
    {
        if ($this->generation !== $generation) {
            throw TenantBoundaryException::staleObject();
        }
    }

    public function bindContext(TenantContext $context): void
    {
        if ($this->context !== null && $this->context !== $context) {
            throw TenantBoundaryException::contextAlreadyBound();
        }
        $this->context = $context;
    }

    /** Pin the entire managed graph to one request tenant, including lazy references. */
    public function requireTenant(): string
    {
        $tenant = $this->context?->require() ?? throw MissingTenantContextException::beforeRls();
        $this->owner ??= $tenant;
        if ($this->owner !== $tenant) {
            throw TenantBoundaryException::mapOfAnotherTenant();
        }

        return $tenant;
    }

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
        $this->owner = null;
        ++$this->generation;
    }

    /** How many entities the map holds across classes, for diagnostics. */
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
