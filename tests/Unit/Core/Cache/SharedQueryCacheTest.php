<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Cache;

use KaririCode\ORM\Core\Cache\QueryCache\SharedQueryCache;
use KaririCode\ORM\Tests\Support\ArraySimpleCache;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SharedQueryCacheTest ─────────────────────────────────────────────

/** Read-model rows on PSR-16, cleared by a namespace token, never by the backend's clear() (ADR-020). */
final class SharedQueryCacheTest extends TestCase
{
    #[Test]
    public function rowsRoundTripUnderAPortableKeyWithTheirTtl(): void
    {
        $backend = new ArraySimpleCache();
        $cache   = new SharedQueryCache($backend);
        $key     = 'articles:' . hash('sha256', 'SELECT * FROM articles WHERE id = ?|[1]');

        $cache->set($key, [['id' => 1, 'title' => 'Hi']], ttlSeconds: 30);
        $cache->set('default', [['id' => 2]]);
        $cache->set('zero', [['id' => 3]], ttlSeconds: 0);

        self::assertSame([['id' => 1, 'title' => 'Hi']], $cache->get($key));
        self::assertNull($cache->get('missing'));
        $rowTtls = array_values(array_filter($backend->ttls, static fn(string $stored): bool => $stored !== 'orm.q.namespace', ARRAY_FILTER_USE_KEY));
        self::assertSame([30, null, null], $rowTtls, 'no TTL and a TTL of 0 pass PSR-16\'s null');
        foreach (array_keys($backend->values) as $stored) {
            self::assertMatchesRegularExpression('/\Aorm\.q\.[A-Za-z0-9_.]{1,58}\z/', $stored);
        }
        $token = $backend->get('orm.q.namespace');
        self::assertIsString($token);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $token, 'a 64-bit token');
    }

    #[Test]
    public function deleteAndClear(): void
    {
        $backend = new ArraySimpleCache();
        $backend->set('other_app_key', 'kept');
        $cache = new SharedQueryCache($backend);
        $cache->set('a', [['id' => 1]]);
        $cache->set('b', [['id' => 2]]);

        $cache->delete('a');
        self::assertNull($cache->get('a'));
        self::assertSame([['id' => 2]], $cache->get('b'));

        $cache->clear();
        self::assertNull($cache->get('b'));
        self::assertSame(0, $backend->clears);
        self::assertSame('kept', $backend->get('other_app_key'), 'a shared backend keeps its other keys');
    }

    #[Test]
    public function onlyTheRowsOfAListAreRead(): void
    {
        $backend = new ArraySimpleCache();
        $cache   = new SharedQueryCache($backend);
        $cache->set('a', [['id' => 1]]);
        $stored = array_values(array_filter(array_keys($backend->values), static fn(string $key): bool => $key !== 'orm.q.namespace'))[0];

        $backend->set($stored, [['id' => 1], 'junk', ['id' => 2]]);
        self::assertSame([['id' => 1], ['id' => 2]], $cache->get('a'));

        $backend->set($stored, ['x' => ['id' => 1]]);
        self::assertNull($cache->get('a'), 'not a list');
    }

    #[Test]
    public function aLostNamespaceTokenNeverBringsOldRowsBack(): void
    {
        $backend = new ArraySimpleCache();
        $cache   = new SharedQueryCache($backend);
        $cache->set('a', [['id' => 1]]);

        $backend->delete('orm.q.namespace');

        self::assertNull($cache->get('a'));
    }
}
