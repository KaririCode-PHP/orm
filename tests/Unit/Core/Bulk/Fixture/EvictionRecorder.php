<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Bulk\Fixture;

use KaririCode\ORM\Core\Cache\EntityCache;

/** An EntityCache that records the classes it is told to evict. */
final class EvictionRecorder implements EntityCache
{
    /** @var list<string> */
    public array $evictedClasses = [];

    #[\Override]
    public function get(string $class, mixed $id): ?array
    {
        return null;
    }

    #[\Override]
    public function set(string $class, mixed $id, array $row, ?int $ttl = null): void {}

    #[\Override]
    public function invalidate(string $class, mixed $id): void {}

    #[\Override]
    public function invalidateClass(string $class): void
    {
        $this->evictedClasses[] = $class;
    }

    #[\Override]
    public function invalidateRegion(string $region): void {}
}
