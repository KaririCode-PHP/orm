<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Cache;

use KaririCode\ORM\Core\Cache\CacheRegion;
use KaririCode\ORM\Core\Cache\SecondLevelCache;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Tests\Support\FrozenClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SecondLevelCacheTest ─────────────────────────────────────────────

/** Rows per region: TTL precedence, expiry on read, the LRU bound and eviction by row, class or region. */
final class SecondLevelCacheTest extends TestCase
{
    private FrozenClock $clock;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock();
    }

    #[Test]
    public function aRowIsStoredAndReturnedAsAPlainValue(): void
    {
        $cache = $this->cache(cacheRegion: 'orders');
        $cache->set(Entity::class, 'uuid-1', ['id' => 'uuid-1', 'total' => 10]);

        self::assertSame(['id' => 'uuid-1', 'total' => 10], $cache->get(Entity::class, 'uuid-1'));
        self::assertNull($cache->get(Entity::class, 'uuid-2'));
    }

    #[Test]
    public function aClassWithoutARegionBypassesTheCache(): void
    {
        $cache = $this->cache(cacheRegion: null);
        $cache->set(Entity::class, 'uuid-1', ['id' => 'uuid-1']);

        self::assertNull($cache->get(Entity::class, 'uuid-1'));
    }

    #[Test]
    public function theTtlGivenWinsOverTheRegionsAndExpiresOnRead(): void
    {
        $cache = $this->cache(cacheRegion: 'orders', regions: ['orders' => new CacheRegion('orders', ttl: 600)]);
        $cache->set(Entity::class, 'short', ['id' => 'short'], ttl: 10);
        $cache->set(Entity::class, 'region', ['id' => 'region']);
        $cache->set(Entity::class, 'forever', ['id' => 'forever'], ttl: 0);

        $this->clock->advance(11);
        self::assertNull($cache->get(Entity::class, 'short'), 'its own 10 s');
        self::assertNotNull($cache->get(Entity::class, 'region'));

        $this->clock->advance(600);
        self::assertNull($cache->get(Entity::class, 'region'), "the region's 600 s");
        self::assertNotNull($cache->get(Entity::class, 'forever'), '0 never expires');
    }

    #[Test]
    public function anUnconfiguredRegionKeepsRowsFiveMinutes(): void
    {
        self::assertSame([300, 0], [(new CacheRegion('any'))->ttl, (new CacheRegion('any'))->maxItems], 'the defaults');

        $cache = $this->cache(cacheRegion: 'orders');
        $cache->set(Entity::class, 'a', ['id' => 'a']);

        $this->clock->advance(300);
        self::assertNotNull($cache->get(Entity::class, 'a'));
        $this->clock->advance(1);
        self::assertNull($cache->get(Entity::class, 'a'));
    }

    #[Test]
    public function aRegionKeepsMaxItemsDroppingTheLeastRecentlyUsed(): void
    {
        $cache = $this->cache(cacheRegion: 'catalog', regions: ['catalog' => new CacheRegion('catalog', ttl: 0, maxItems: 2)]);
        $cache->set(Entity::class, 'a', ['id' => 'a']);
        $cache->set(Entity::class, 'b', ['id' => 'b']);
        $cache->get(Entity::class, 'a');
        $cache->set(Entity::class, 'c', ['id' => 'c']);

        self::assertNull($cache->get(Entity::class, 'b'), 'b was the least recently used');
        self::assertNotNull($cache->get(Entity::class, 'a'));
        self::assertNotNull($cache->get(Entity::class, 'c'));

        $cache->set(Entity::class, 'c', ['id' => 'c', 'v' => 2]);
        self::assertSame(['id' => 'c', 'v' => 2], $cache->get(Entity::class, 'c'), 'a rewrite replaces the row');
        self::assertNotNull($cache->get(Entity::class, 'a'), 'and takes no extra place');
    }

    #[Test]
    public function invalidationByRowClassAndRegion(): void
    {
        $cache = $this->cache(cacheRegion: 'catalog');
        foreach (['a', 'b', 'c'] as $id) {
            $cache->set(Entity::class, $id, ['id' => $id]);
        }

        $cache->invalidate(Entity::class, 'a');
        self::assertNull($cache->get(Entity::class, 'a'));
        self::assertNotNull($cache->get(Entity::class, 'b'));

        $cache->invalidateClass(Entity::class);
        self::assertNull($cache->get(Entity::class, 'b'));

        $cache->set(Entity::class, 'd', ['id' => 'd']);
        $cache->invalidateRegion('catalog');
        self::assertNull($cache->get(Entity::class, 'd'));
    }

    #[Test]
    public function aCompositeIdIsTheSameKeyInAnyOrderAndType(): void
    {
        $cache = $this->cache(cacheRegion: 'stock');
        $cache->set(Entity::class, ['bin' => '7', 'sku' => 'A'], ['bin' => 7, 'sku' => 'A']);

        self::assertNotNull($cache->get(Entity::class, ['sku' => 'A', 'bin' => 7]));
        $cache->invalidate(Entity::class, ['sku' => 'A', 'bin' => 7]);
        self::assertNull($cache->get(Entity::class, ['bin' => '7', 'sku' => 'A']));
    }

    #[Test]
    public function keysOfClassesSharingAPrefixNeverMeet(): void
    {
        $region = new CacheRegion('r');

        self::assertNotSame($region->cacheKey('App\\Product', '1'), $region->cacheKey('App\\ProductVariant', '1'));
        self::assertSame('r:App_Product::1', $region->cacheKey('App\\Product', 1));
        self::assertSame('r:App_Stock::{"bin":"7","sku":"A"}', $region->cacheKey('App\\Stock', ['sku' => 'A', 'bin' => 7]));
    }

    /** @param array<string, CacheRegion> $regions */
    private function cache(?string $cacheRegion, array $regions = []): SecondLevelCache
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $metadata->register(new ClassMetadata(
            class: Entity::class,
            table: 'items',
            schema: 'public',
            rlsEnabled: false,
            readOnly: false,
            idColumn: new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true),
            columns: [],
            relations: [],
            embedded: [],
            lifecycleCallbacks: [],
            cacheRegion: $cacheRegion,
        ));

        return new SecondLevelCache(metadata: $metadata, regions: $regions, clock: $this->clock);
    }
}
