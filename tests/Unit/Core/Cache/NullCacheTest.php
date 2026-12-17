<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Cache;

use KaririCode\ORM\Core\Cache\NullCache;
use PHPUnit\Framework\TestCase;

// ── NullCacheTest ────────────────────────────────────────────────────

final class NullCacheTest extends TestCase
{
    public function testNothingIsStored(): void
    {
        $cache = new NullCache();
        $cache->set(\stdClass::class, 'id-1', ['id' => 'id-1']);
        $cache->invalidate(\stdClass::class, 'id-1');
        $cache->invalidateClass(\stdClass::class);
        $cache->invalidateRegion('any');

        self::assertNull($cache->get(\stdClass::class, 'id-1'));
    }
}
