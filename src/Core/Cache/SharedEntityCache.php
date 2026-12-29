<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Cache;

use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use Psr\SimpleCache\CacheInterface;

// ── SharedEntityCache ────────────────────────────────────────────────

/**
 * The second-level entity cache on a PSR-16 backend shared between
 * processes (Redis, Memcached, APCu through their PSR-16 adapters): the
 * rows of #[Cacheable] entities, keyed by class and identity, never the
 * instances, as SecondLevelCache keeps them in-process.
 *
 * PSR-16 has no way to delete a group of keys, so every key carries two
 * version tokens, one for the class and one for its region:
 * invalidateClass() and invalidateRegion() write a new token and the old
 * rows become unreachable until the backend expires them. A token the
 * backend lost is replaced by a new one, never read as an old value, so an
 * eviction cannot bring stale rows back. Keys are hashed into PSR-16's
 * portable form (letters, digits, dot and underscore, under 64 characters).
 * A row lives for the TTL set() is given (the entity's #[Cacheable(ttl)])
 * or else its CacheRegion's; 0 passes a null TTL, the backend's default
 * duration or, without one, no expiry (PSR-16). maxItems is left to the
 * backend's own eviction.
 *
 * Preconditions: the backend stores arrays of scalars and null as given;
 * every process sharing it maps the same entities. As with
 * SecondLevelCache, a class whose metadata the registry has not read
 * bypasses the cache.
 *
 * Thread-safety: as safe as the backend; concurrent invalidations each
 * write a fresh token.
 *
 * Side effects: reads and writes the PSR-16 backend.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Cacheable;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Cache\SharedEntityCache;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use Psr\SimpleCache\CacheInterface;
 *
 * #[Entity(table: 'products'), Cacheable(region: 'catalog')]
 * final class Product implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $metadata->get(Product::class);
 * // stands for the PSR-16 adapter of your Redis, Memcached or APCu
 * $backend = new class implements CacheInterface {
 *     private array $data = [];
 *     public function get(string $key, mixed $default = null): mixed
 *     {
 *         return $this->data[$key] ?? $default;
 *     }
 *     public function set(string $key, mixed $value, $ttl = null): bool
 *     {
 *         $this->data[$key] = $value;
 *         return true;
 *     }
 *     public function delete(string $key): bool { unset($this->data[$key]); return true; }
 *     public function clear(): bool { $this->data = []; return true; }
 *     public function has(string $key): bool { return isset($this->data[$key]); }
 *     public function getMultiple(iterable $keys, mixed $default = null): iterable
 *     {
 *         foreach ($keys as $key) { yield $key => $this->get($key, $default); }
 *     }
 *     public function setMultiple(iterable $values, $ttl = null): bool { return false; }
 *     public function deleteMultiple(iterable $keys): bool { return false; }
 * };
 *
 * $web = new SharedEntityCache($backend, $metadata);
 * $worker = new SharedEntityCache($backend, $metadata);
 * $web->set(Product::class, 7, ['id' => 7]);
 * assert($worker->get(Product::class, 7) === ['id' => 7]);
 *
 * $worker->invalidateRegion('catalog');
 * assert($web->get(Product::class, 7) === null);
 * ```
 *
 * References: ADR-018, ADR-020; PSR-16; SPEC-001 §11.1.
 *
 * @api
 */
final class SharedEntityCache implements EntityCache
{
    /**
     * @param array<string, CacheRegion> $regions region name → config
     * @param string                     $prefix  namespace of every key; letters, digits, dot and underscore
     */
    public function __construct(
        private readonly CacheInterface   $cache,
        private readonly MetadataRegistry $metadata,
        private readonly array            $regions = [],
        private readonly string           $prefix = 'orm',
    ) {}

    #[\Override]
    public function get(string $class, mixed $id): ?array
    {
        $region = $this->regionFor($class);

        return $region !== null ? self::rowOf($this->cache->get($this->rowKey(region: $region, class: $class, id: $id))) : null;
    }

    #[\Override]
    public function set(string $class, mixed $id, array $row, ?int $ttl = null): void
    {
        $region = $this->regionFor($class);
        if ($region === null) {
            return;
        }

        $seconds = $ttl ?? $region->ttl;
        $this->cache->set(key: $this->rowKey(region: $region, class: $class, id: $id), value: $row, ttl: $seconds > 0 ? $seconds : null);
    }

    #[\Override]
    public function invalidate(string $class, mixed $id): void
    {
        $region = $this->regionFor($class);
        if ($region !== null) {
            $this->cache->delete($this->rowKey(region: $region, class: $class, id: $id));
        }
    }

    #[\Override]
    public function invalidateClass(string $class): void
    {
        if ($this->regionFor($class) !== null) {
            $this->cache->set($this->versionKey('class', $class), self::token());
        }
    }

    #[\Override]
    public function invalidateRegion(string $region): void
    {
        $this->cache->set($this->versionKey('region', $region), self::token());
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * The row's key under the current tokens of its class and its region.
     *
     * @param class-string $class
     */
    private function rowKey(CacheRegion $region, string $class, mixed $id): string
    {
        $versions = [$this->versionKey('class', $class), $this->versionKey('region', $region->name)];
        $found    = iterator_to_array($this->cache->getMultiple($versions));
        $tokens   = array_map(fn(string $versionKey): string => self::tokenOf($found[$versionKey] ?? null) ?? $this->renew($versionKey), $versions);

        return $this->key('row', implode('|', [$region->cacheKey($class, $id), ...$tokens]));
    }

    /** A new token for a version the backend lost, stored before it is used. */
    private function renew(string $versionKey): string
    {
        $token = self::token();
        $this->cache->set($versionKey, $token);

        return $token;
    }

    private function versionKey(string $kind, string $name): string
    {
        return $this->key('v', "{$kind}|{$name}");
    }

    private function key(string $kind, string $value): string
    {
        return "{$this->prefix}.{$kind}." . hash('xxh128', $value);
    }

    /** @param class-string $class */
    private function regionFor(string $class): ?CacheRegion
    {
        if (!$this->metadata->has($class)) {
            return null;
        }
        $name = $this->metadata->get($class)->cacheRegion;

        return $name !== null ? $this->regions[$name] ?? new CacheRegion($name) : null;
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(8));
    }

    private static function tokenOf(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** @return array<string, mixed>|null the row under its column names, null for anything else */
    private static function rowOf(mixed $value): ?array
    {
        return is_array($value) ? array_combine(array_map(strval(...), array_keys($value)), array_values($value)) : null;
    }
}
