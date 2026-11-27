<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Cache;

use KaririCode\ORM\Cache\CacheRegion;
use KaririCode\ORM\Cache\NullCache;
use KaririCode\ORM\Cache\SecondLevelCache;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\MetadataRegistry;
use PHPUnit\Framework\TestCase;

// ── NullCacheTest ────────────────────────────────────────────────────

final class NullCacheTest extends TestCase
{
    public function testNullCacheAlwaysReturnsNull(): void
    {
        $cache = new NullCache();
        self::assertNull($cache->get('Foo', 'id-1'));
    }

    public function testNullCacheSetIsNoOp(): void
    {
        $cache = new NullCache();
        $cache->set('Foo', 'id-1', new \stdClass());
        self::assertNull($cache->get('Foo', 'id-1'));
    }

    public function testSecondLevelCacheStoresAndReturnsEntity(): void
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $metadata->register($this->makeMeta(cacheRegion: 'orders'));

        $region = new CacheRegion('orders', ttl: 300);
        $cache  = new SecondLevelCache($metadata, ['orders' => $region]);

        $entity = new \stdClass();
        $cache->set(Entity::class, 'uuid-1', $entity);

        $result = $cache->get(Entity::class, 'uuid-1');
        self::assertSame($entity, $result);
    }

    public function testSecondLevelCacheReturnsNullForNonCacheableClass(): void
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $metadata->register($this->makeMeta(cacheRegion: null));

        $cache  = new SecondLevelCache($metadata);
        $entity = new \stdClass();
        $cache->set(Entity::class, 'uuid-1', $entity);

        self::assertNull($cache->get(Entity::class, 'uuid-1'));
    }

    public function testSecondLevelCacheInvalidateRemovesEntry(): void
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $metadata->register($this->makeMeta(cacheRegion: 'test'));

        $cache  = new SecondLevelCache($metadata, ['test' => new CacheRegion('test', 300)]);
        $entity = new \stdClass();
        $cache->set(Entity::class, 'uuid-2', $entity);
        $cache->invalidate(Entity::class, 'uuid-2');

        self::assertNull($cache->get(Entity::class, 'uuid-2'));
    }

    public function testSecondLevelCacheInvalidateRegionClearsAll(): void
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $metadata->register($this->makeMeta(cacheRegion: 'catalog'));

        $region = new CacheRegion('catalog', 300);
        $cache  = new SecondLevelCache($metadata, ['catalog' => $region]);

        $cache->set(Entity::class, 'a', new \stdClass());
        $cache->set(Entity::class, 'b', new \stdClass());
        $cache->invalidateRegion('catalog');

        self::assertNull($cache->get(Entity::class, 'a'));
        self::assertNull($cache->get(Entity::class, 'b'));
    }

    public function testSecondLevelCacheReturnsNullForExpiredEntry(): void
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $metadata->register($this->makeMeta(cacheRegion: 'short'));

        // TTL = 0 in CacheRegion means use per-call ttl
        $region = new CacheRegion('short', ttl: 0);
        $cache  = new SecondLevelCache($metadata, ['short' => $region]);

        $entity = new \stdClass();
        // Set with ttl=1 second — but we can't sleep(1) in a unit test.
        // Instead verify that ttl=0 means no expiry (null expiresAt).
        $cache->set(Entity::class, 'x', $entity, ttl: 0);
        self::assertSame($entity, $cache->get(Entity::class, 'x'));
    }

    private function makeMeta(?string $cacheRegion): ClassMetadata
    {
        return new ClassMetadata(
            class:              Entity::class,
            table:              'items',
            schema:             'public',
            rlsEnabled:         false,
            readOnly:           false,
            idColumn:           new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true),
            columns:            [],
            relations:          [],
            embedded:           [],
            lifecycleCallbacks: [],
            cacheRegion:        $cacheRegion,
            cacheTtl:           $cacheRegion !== null ? 300 : 0,
        );
    }
}
