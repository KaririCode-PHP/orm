<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Cache;

use KaririCode\ORM\Core\Cache\CacheRegion;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── CacheRegionTest ──────────────────────────────────────────────────

final class CacheRegionTest extends TestCase
{
    #[Test]
    public function scalarIdsKeepTheirForm(): void
    {
        self::assertSame('products:App_Product::5', (new CacheRegion('products'))->cacheKey('App\\Product', 5));
    }

    #[Test]
    public function compositeIdsNeverShareAKey(): void
    {
        $region = new CacheRegion('lines');

        $first  = $region->cacheKey('App\\Line', ['order_id' => 1, 'line_no' => 2]);
        $second = $region->cacheKey('App\\Line', ['order_id' => 1, 'line_no' => 3]);

        self::assertNotSame($first, $second);
        self::assertStringNotContainsString('Array', $first);
        self::assertSame($first, $region->cacheKey('App\\Line', ['order_id' => 1, 'line_no' => 2]));
    }
}
