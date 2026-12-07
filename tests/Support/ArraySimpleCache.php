<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Support;

use Psr\SimpleCache\CacheInterface;

// ── ArraySimpleCache ─────────────────────────────────────────────────

/** A PSR-16 cache in an array that records the TTL of each write and refuses keys PSR-16 reserves. */
final class ArraySimpleCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $values = [];

    /** @var array<string, int|null> */
    public array $ttls = [];

    public int $clears = 0;

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists(self::checked($key), $this->values) ? $this->values[$key] : $default;
    }

    #[\Override]
    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
    {
        $this->values[self::checked($key)] = $value;
        $this->ttls[$key]                  = $ttl instanceof \DateInterval ? null : $ttl;

        return true;
    }

    #[\Override]
    public function delete(string $key): bool
    {
        unset($this->values[self::checked($key)], $this->ttls[$key]);

        return true;
    }

    #[\Override]
    public function clear(): bool
    {
        ++$this->clears;
        $this->values = [];
        $this->ttls   = [];

        return true;
    }

    /** @return iterable<string, mixed> */
    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    /** @param iterable<mixed, mixed> $values */
    #[\Override]
    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            if (is_string($key) || is_int($key)) {
                $this->set(key: (string) $key, value: $value, ttl: $ttl);
            }
        }

        return true;
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    #[\Override]
    public function has(string $key): bool
    {
        return array_key_exists(self::checked($key), $this->values);
    }

    /** PSR-16 §1.2.1: the portable key characters, at most 64 of them, none of {}()/\@: */
    private static function checked(string $key): string
    {
        if (preg_match('/\A[A-Za-z0-9_.]{1,64}\z/', $key) !== 1) {
            throw new \InvalidArgumentException("not a portable PSR-16 key: {$key}");
        }

        return $key;
    }
}
