<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache;

use KaririCode\ORM\Mapping\MetadataRegistry;

// ── SecondLevelCache ─────────────────────────────────────────────────

/**
 * In-process EntityCache: entities of #[Cacheable] classes kept as object
 * references in a PHP array, partitioned by region.
 *
 * The region of a class comes from its ClassMetadata, read only when the
 * MetadataRegistry has already loaded the class; others bypass the cache.
 * The TTL is the CacheRegion's for that region (CacheRegion(name, 300) when
 * not configured); the per-call ttl applies only when the region's is 0.
 * Expired entries are dropped when read. Callers drive it: no ORM component
 * invalidates it after a flush.
 *
 * Preconditions: cached objects are the managed instances themselves, so a
 * change to one is visible to every reader before any flush; share it
 * across requests only for entities you treat as read-only.
 *
 * Thread-safety: per-process state with no locking; in a long-running
 * worker it survives requests unless invalidateRegion() is called.
 *
 * Side effects: memory only.
 *
 * Example:
 *
 *     $regions = ['catalog' => new CacheRegion('catalog', ttl: 600)];
 *     $cache   = new SecondLevelCache($metadata, $regions);
 *     $cache->set(class: Product::class, id: $id, entity: $product);
 *
 * References: SPEC-001 §11.1; QD-V433-COMPLIANCE (findings).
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
