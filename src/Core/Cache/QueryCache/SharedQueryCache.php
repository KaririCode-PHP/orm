<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Cache\QueryCache;

use KaririCode\ORM\Contract\QueryCache;
use Psr\SimpleCache\CacheInterface;

// ── SharedQueryCache ─────────────────────────────────────────────────

/**
 * The read-model result cache on a PSR-16 backend shared between
 * processes: raw rows by key, never entities, as ArrayQueryCache keeps them
 * in-process.
 *
 * Keys are hashed with a namespace token into PSR-16's portable form.
 * clear() writes a new token instead of calling the backend's clear(),
 * which would wipe every other user of a shared backend; the old rows
 * become unreachable until the backend expires them. A TTL of 0 passes a
 * null TTL: the backend's default duration or, without one, no expiry
 * (PSR-16).
 *
 * Preconditions: the backend stores lists of rows of scalars and null as
 * given.
 *
 * Thread-safety: as safe as the backend.
 *
 * Side effects: reads and writes the PSR-16 backend.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Cache\QueryCache\SharedQueryCache;
 * use Psr\SimpleCache\CacheInterface;
 *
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
 * $web = new SharedQueryCache($backend);
 * $worker = new SharedQueryCache($backend);
 * $web->set('articles:latest', [['id' => 7]], ttlSeconds: 30);
 * assert($worker->get('articles:latest') === [['id' => 7]]);
 *
 * $worker->clear();
 * assert($web->get('articles:latest') === null);
 * ```
 *
 * References: ADR-012, ADR-020; PSR-16; SPEC-001 §11.2.
 *
 * @api
 */
final class SharedQueryCache implements QueryCache
{
    /** @param string $prefix namespace of every key; letters, digits, dot and underscore */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly string         $prefix = 'orm',
    ) {}

    #[\Override]
    public function get(string $key): ?array
    {
        return self::rowsOf($this->cache->get($this->key($key)));
    }

    #[\Override]
    public function set(string $key, array $rows, int $ttlSeconds = 0): void
    {
        $this->cache->set(key: $this->key($key), value: $rows, ttl: $ttlSeconds > 0 ? $ttlSeconds : null);
    }

    #[\Override]
    public function delete(string $key): void
    {
        $this->cache->delete($this->key($key));
    }

    #[\Override]
    public function clear(): void
    {
        $this->cache->set($this->namespaceKey(), bin2hex(random_bytes(8)));
    }

    // ── Private ──────────────────────────────────────────────────────────

    private function key(string $key): string
    {
        return "{$this->prefix}.q." . hash('xxh128', "{$this->namespaceToken()}|{$key}");
    }

    /** The current namespace token; a lost one is replaced, never read as an old value. */
    private function namespaceToken(): string
    {
        return self::tokenOf($this->cache->get($this->namespaceKey())) ?? $this->renewNamespace();
    }

    private function renewNamespace(): string
    {
        $token = bin2hex(random_bytes(8));
        $this->cache->set($this->namespaceKey(), $token);

        return $token;
    }

    private function namespaceKey(): string
    {
        return "{$this->prefix}.q.namespace";
    }

    private static function tokenOf(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** @return list<array<string, mixed>>|null the rows under their column names, null for anything but a list */
    private static function rowsOf(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }

        return array_map(
            static fn(array $row): array => array_combine(array_map(strval(...), array_keys($row)), array_values($row)),
            array_values(array_filter($value, is_array(...))),
        );
    }
}
