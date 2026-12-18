<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Cache;

use KaririCode\ORM\Core\Cache\CacheRegion;
use KaririCode\ORM\Core\Cache\SharedEntityCache;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\CardPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PaymentFixture;
use KaririCode\ORM\Tests\Support\ArraySimpleCache;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SharedEntityCacheTest ────────────────────────────────────────────

/**
 * The second-level cache on PSR-16: rows by class and id, portable keys,
 * groups invalidated by version tokens a lost token cannot undo (ADR-020).
 */
final class SharedEntityCacheTest extends TestCase
{
    private ArraySimpleCache $backend;
    private MetadataRegistry $metadata;
    private SharedEntityCache $cache;

    protected function setUp(): void
    {
        $this->backend  = new ArraySimpleCache();
        $this->metadata = new MetadataRegistry(new AttributeReader());
        $this->metadata->get(PaymentFixture::class);
        $this->cache = new SharedEntityCache($this->backend, $this->metadata, ['default' => new CacheRegion('default', ttl: 120)]);
    }

    #[Test]
    public function aRowRoundTripsWithItsTtl(): void
    {
        $this->cache->set(PaymentFixture::class, 1, ['id' => 1, 'kind' => 'card']);
        $this->cache->set(PaymentFixture::class, 2, ['id' => 2, 'kind' => 'pix'], ttl: 30);
        $this->cache->set(PaymentFixture::class, 3, ['id' => 3, 'kind' => 'pix'], ttl: 0);

        self::assertSame(['id' => 1, 'kind' => 'card'], $this->cache->get(PaymentFixture::class, 1));
        self::assertNull($this->cache->get(PaymentFixture::class, 9));
        $rowTtls = array_values(array_filter($this->backend->ttls, static fn(?int $ttl, string $key): bool => str_starts_with($key, 'orm.row.'), ARRAY_FILTER_USE_BOTH));
        self::assertSame([120, 30, null], $rowTtls, 'the region\'s, the entity\'s, and no expiry for 0');
    }

    #[Test]
    public function everyKeyIsPortable(): void
    {
        $this->cache->set(PaymentFixture::class, ['b' => 2, 'a' => 1], ['id' => 1]);

        foreach (array_keys($this->backend->values) as $key) {
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.]{1,64}\z/', $key);
        }
    }

    #[Test]
    public function invalidateDropsOneRow(): void
    {
        $this->cache->set(PaymentFixture::class, 1, ['id' => 1]);
        $this->cache->set(PaymentFixture::class, 2, ['id' => 2]);

        $this->cache->invalidate(PaymentFixture::class, 1);

        self::assertNull($this->cache->get(PaymentFixture::class, 1));
        self::assertSame(['id' => 2], $this->cache->get(PaymentFixture::class, 2));
    }

    #[Test]
    public function aClassOrARegionIsInvalidatedByANewToken(): void
    {
        $this->cache->set(PaymentFixture::class, 1, ['id' => 1]);
        $this->cache->invalidateClass(PaymentFixture::class);
        self::assertNull($this->cache->get(PaymentFixture::class, 1), 'after invalidateClass()');

        $this->cache->set(PaymentFixture::class, 1, ['id' => 1]);
        $this->cache->invalidateRegion('default');
        self::assertNull($this->cache->get(PaymentFixture::class, 1), 'after invalidateRegion()');
        self::assertSame(0, $this->backend->clears, 'the backend is never cleared');
        foreach ($this->backend->values as $key => $value) {
            if (str_starts_with($key, 'orm.v.')) {
                self::assertIsString($value);
                self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $value, 'a 64-bit token');
            }
        }
    }

    #[Test]
    public function aLostTokenNeverBringsStaleRowsBack(): void
    {
        $this->cache->set(PaymentFixture::class, 1, ['id' => 1, 'amount' => 100]);
        $this->cache->invalidateClass(PaymentFixture::class);

        // The backend evicts the version tokens
        foreach (array_keys($this->backend->values) as $key) {
            if (str_starts_with($key, 'orm.v.')) {
                $this->backend->delete($key);
            }
        }

        self::assertNull($this->cache->get(PaymentFixture::class, 1));
    }

    #[Test]
    public function aClassWithoutARegionOrUnreadBypassesTheCache(): void
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $cache    = new SharedEntityCache($this->backend, $metadata);

        $cache->set(CardPaymentFixture::class, 1, ['id' => 1]);
        $cache->invalidateClass(CardPaymentFixture::class);

        self::assertNull($cache->get(CardPaymentFixture::class, 1));
        self::assertSame([], $this->backend->values, 'the registry has not read the class');
    }
}
