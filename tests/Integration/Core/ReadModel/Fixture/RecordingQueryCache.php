<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\ReadModel\Fixture;

use KaririCode\ORM\Core\Cache\QueryCache\ArrayQueryCache;
use KaririCode\ORM\Contract\QueryCache;

/** An ArrayQueryCache that records the keys and TTLs it is given. */
final class RecordingQueryCache implements QueryCache
{
    /** @var list<array{string, int}> */
    public array $writes = [];

    /** @var list<string> */
    public array $deletes = [];

    private readonly ArrayQueryCache $cache;

    public function __construct()
    {
        $this->cache = new ArrayQueryCache();
    }

    #[\Override]
    public function get(string $key): ?array
    {
        return $this->cache->get($key);
    }

    #[\Override]
    public function set(string $key, array $rows, int $ttlSeconds = 0): void
    {
        $this->writes[] = [$key, $ttlSeconds];
        $this->cache->set($key, $rows, $ttlSeconds);
    }

    #[\Override]
    public function delete(string $key): void
    {
        $this->deletes[] = $key;
        $this->cache->delete($key);
    }

    #[\Override]
    public function clear(): void
    {
        $this->cache->clear();
    }
}
