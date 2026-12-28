<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Cache;

use Psr\Clock\ClockInterface;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;

// ── SecondLevelCache ─────────────────────────────────────────────────

/**
 * In-process EntityCache: the rows of #[Cacheable] entities in a PHP array,
 * partitioned by region, with a TTL and a size bound per region.
 *
 * The region of a class comes from its ClassMetadata, read only when the
 * MetadataRegistry has already loaded the class; others bypass the cache.
 * A row lives for the ttl set() is given (the entity's #[Cacheable(ttl)])
 * or else the CacheRegion's (CacheRegion(name, 300) when not configured),
 * 0 meaning no expiry; an expired row is dropped when read. A region with
 * maxItems > 0 keeps that many rows, evicting the least recently used.
 *
 * Preconditions: rows are plain values, so a cached row never aliases a
 * managed instance. Other processes' writes do not reach it: in a cluster,
 * the TTL bounds how stale a row can be.
 *
 * Thread-safety: per-process state with no locking; in a long-running
 * worker it survives requests unless invalidateRegion() is called.
 *
 * Side effects: memory only.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Cacheable;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Cache\CacheRegion;
 * use KaririCode\ORM\Core\Cache\SecondLevelCache;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 *
 * #[Entity(table: 'products'), Cacheable(region: 'catalog')]
 * final class Product implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $metadata->get(Product::class);
 *
 * $cache = new SecondLevelCache($metadata, ['catalog' => new CacheRegion('catalog', maxItems: 2)]);
 * foreach ([1, 2, 3] as $id) {
 *     $cache->set(Product::class, $id, ['id' => $id]);
 * }
 *
 * assert($cache->get(Product::class, 1) === null);   // the least recently used row made room
 * assert($cache->get(Product::class, 3) === ['id' => 3]);
 * ```
 *
 * References: ADR-018; SPEC-001 §11.1.
 *
 * @see NullCache for the default no-op implementation
 *
 * @api
 */
final class SecondLevelCache implements EntityCache
{
    /**
     * region → key → [row, expiresAt|null], least recently used first
     * @var array<string, array<string, array{0: array<string, mixed>, 1: ?float}>>
     */
    private array $store = [];

    /**
     * Class → region name index (populated lazily from MetadataRegistry).
     * @var array<class-string, string>
     */
    private array $classRegionIndex = [];

    /**
     * @param array<string, CacheRegion> $regions region name → config
     * @param ClockInterface             $clock   the time TTLs count from; UTC system time by default
     */
    public function __construct(
        private readonly MetadataRegistry $metadata,
        private readonly array            $regions = [],
        private readonly ClockInterface   $clock = new UtcClock(),
    ) {}

    // ── EntityCache ──────────────────────────────────────────────────────

    /**
     * @param class-string $class
     * @return array<string, mixed>|null
     */
    #[\Override]
    public function get(string $class, mixed $id): ?array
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

        unset($this->store[$region->name][$key]);
        if ($entry[1] !== null && $this->seconds() > $entry[1]) {
            return null;
        }

        // A hit becomes the most recently used row
        $this->store[$region->name][$key] = $entry;

        return $entry[0];
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $row
     */
    #[\Override]
    public function set(string $class, mixed $id, array $row, ?int $ttl = null): void
    {
        $region = $this->regionFor($class);
        if ($region === null) {
            return;
        }

        $seconds = $ttl ?? $region->ttl;
        $key     = $region->cacheKey($class, $id);

        unset($this->store[$region->name][$key]);
        $this->store[$region->name][$key] = [$row, $seconds > 0 ? $this->seconds() + (float) $seconds : null];

        $oldest = array_key_first($this->store[$region->name]);
        if ($region->maxItems > 0 && count($this->store[$region->name]) > $region->maxItems && $oldest !== null) {
            unset($this->store[$region->name][$oldest]);
        }
    }

    /** @param class-string $class */
    #[\Override]
    public function invalidate(string $class, mixed $id): void
    {
        $region = $this->regionFor($class);
        if ($region === null) {
            return;
        }
        unset($this->store[$region->name][$region->cacheKey($class, $id)]);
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

    /** The clock's instant as seconds since the epoch, with microseconds. */
    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    /** @param class-string $class */
    private function regionFor(string $class): ?CacheRegion
    {
        if (!isset($this->classRegionIndex[$class])) {
            if (!$this->metadata->has($class)) {
                return null;
            }
            $this->classRegionIndex[$class] = $this->metadata->get($class)->cacheRegion ?? '';
        }

        $regionName = $this->classRegionIndex[$class];
        if ($regionName === '') {
            return null;
        }

        return $this->regions[$regionName] ?? new CacheRegion($regionName);
    }
}
