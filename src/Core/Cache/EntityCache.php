<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Cache;

// ── EntityCache ──────────────────────────────────────────────────────

/**
 * Port for the second-level entity cache: the rows of #[Cacheable]
 * entities, keyed by class and identity, never the instances.
 *
 * AbstractRepository::find() reads through it: an IdentityMap miss asks the
 * cache, a cache miss queries the database and stores the row as read. The
 * unit of work evicts the rows of the entities a flush changed or removed,
 * after the outermost commit; BulkOperator evicts the class after its
 * update(), delete() and upsert(). A hit is hydrated like a row from the
 * database, so the entity it gives is a new managed instance with its
 * snapshot and its postLoad. The ORM ships SecondLevelCache (in-process)
 * and NullCache.
 *
 * Preconditions: the class's metadata defines the region (#[Cacheable]);
 * an id is the identity ClassMetadata gives (an array when composite); a
 * row is column => database value, as the driver returned it.
 *
 * Thread-safety: implementation-defined; the in-process one is per worker.
 *
 * Side effects: implementation-defined.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Cacheable;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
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
 * $cache = new SecondLevelCache($metadata);
 * $cache->set(Product::class, 7, ['id' => 7, 'name' => 'Notebook']);
 * assert($cache->get(Product::class, 7)['name'] === 'Notebook');
 *
 * $cache->invalidate(Product::class, 7);
 * assert($cache->get(Product::class, 7) === null);
 * ```
 *
 * References: ADR-018; SPEC-001 §11.1; Doctrine ORM 3.7, Second Level
 * Cache ("caches only entity identifier and values").
 *
 * @see NullCache
 * @see SecondLevelCache
 *
 * @api
 */
interface EntityCache
{
    /**
     * The cached row, or null when there is none or it expired.
     *
     * @param class-string $class
     * @return array<string, mixed>|null
     */
    public function get(string $class, mixed $id): ?array;

    /**
     * Stores a row.
     *
     * @param class-string         $class
     * @param array<string, mixed> $row
     * @param int|null             $ttl   seconds, 0 for no expiry; null takes the region's
     */
    public function set(string $class, mixed $id, array $row, ?int $ttl = null): void;

    /**
     * Removes a single row from the cache.
     *
     * @param class-string $class
     */
    public function invalidate(string $class, mixed $id): void;

    /**
     * Removes all rows of the given entity class.
     *
     * @param class-string $class
     */
    public function invalidateClass(string $class): void;

    /**
     * Removes all rows in the given cache region.
     */
    public function invalidateRegion(string $region): void;
}
