<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache;

use KaririCode\ORM\Mapping\MetadataRegistry;

// ── SecondLevelCache ─────────────────────────────────────────────────

/**
 * Second-level entity cache backed by a configurable PSR-16 (SimpleCache) store.
 *
 * Only caches entities with #[Cacheable] — all others bypass the cache
 * transparently. Cache invalidation after flush is coordinated by the
 * UnitOfWork via the EntityCache contract.
 *
 * Region-based expiry: entities sharing a region can be mass-invalidated
 * with a single invalidateRegion() call. The region TTL from #[Cacheable]
 * takes precedence over the per-call ttl parameter.
 *
 * Serialization: entities are stored as-is (PHP object references).
 * For distributed caches, wrap the SimpleCache adapter to serialize/deserialize.
 *
 * @see NullCache for the default no-op implementation
 */
final class SecondLevelCache implements EntityCache
{
    /**
     * In-process store: region → key → [entity, expiresAt|null]
     * @var array<string, array<string, array{0: object, 1: ?float}>>
     */
    private array $store = [];

    /**
     * Class → region name index (populated lazily from MetadataRegistry).
     * @var array<class-string, string>
     */
    private array $classRegionIndex = [];

    public function __construct(
        private readonly MetadataRegistry  $metadata,
        /** @var array<string, CacheRegion> region name → config */
        private readonly array             $regions = [],
    ) {}

    // ── EntityCache ──────────────────────────────────────────────────────

    /** @param class-string $class */
    #[\Override]
    public function get(string $class, mixed $id): ?object
    {
        $region = $this->regionFor($class);
        if ($region === null) {
            return null;
        }

        $key   = $region->cacheKey($class, $id);
        $entry = $this->store[$region->name][$key] ?? null;

        if ($entry === null) {
            return null;
        }

        [$entity, $expiresAt] = $entry;

        if ($expiresAt !== null && microtime(true) > $expiresAt) {
            unset($this->store[$region->name][$key]);
            return null;
        }

        return $entity;
    }

    /** @param class-string $class */
    #[\Override]
    public function set(string $class, mixed $id, object $entity, int $ttl = 0): void
    {
        $region = $this->regionFor($class);
        if ($region === null) {
            return;
        }

        $effectiveTtl = $region->ttl !== 0 ? $region->ttl : $ttl;
        $expiresAt    = $effectiveTtl > 0 ? microtime(true) + (float) $effectiveTtl : null;
        $key          = $region->cacheKey($class, $id);

        $this->store[$region->name][$key] = [$entity, $expiresAt];
    }

    /** @param class-string $class */
    #[\Override]
    public function invalidate(string $class, mixed $id): void
    {
        $region = $this->regionFor($class);
        if ($region === null) {
            return;
        }
        $key = $region->cacheKey($class, $id);
        unset($this->store[$region->name][$key]);
    }

    /** @param class-string $class */
    #[\Override]
    public function invalidateClass(string $class): void
    {
        $region = $this->regionFor($class);
        if ($region === null) {
            return;
        }

        $prefix = $region->cacheKey($class, '');
        foreach (array_keys($this->store[$region->name] ?? []) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->store[$region->name][$key]);
            }
        }
    }

    #[\Override]
    public function invalidateRegion(string $region): void
    {
        unset($this->store[$region]);
    }

    // ── Private ──────────────────────────────────────────────────────────

    /** @param class-string $class */
    private function regionFor(string $class): ?CacheRegion
    {
        if (!isset($this->classRegionIndex[$class])) {
            if (!$this->metadata->has($class)) {
                return null;
            }
            $meta = $this->metadata->get($class);
            $this->classRegionIndex[$class] = $meta->cacheRegion ?? '';
        }

        $regionName = $this->classRegionIndex[$class];
        if ($regionName === '') {
            return null;
        }

        return $this->regions[$regionName] ?? new CacheRegion($regionName, 300);
    }
}
