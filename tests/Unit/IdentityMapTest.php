<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Identity\IdentityMap;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── IdentityMapTest ──────────────────────────────────────────────────

final class IdentityMapTest extends TestCase
{
    private IdentityMap $map;

    protected function setUp(): void
    {
        $this->map = new IdentityMap();
    }

    #[Test]
    public function storeAndGet(): void
    {
        $entity = $this->mockEntity();
        $this->map->store(self::class, 'abc-123', $entity);

        self::assertSame($entity, $this->map->get(self::class, 'abc-123'));
    }

    #[Test]
    public function hasReturnsFalseForUnknown(): void
    {
        self::assertFalse($this->map->has(self::class, 'unknown'));
    }

    #[Test]
    public function hasReturnsTrueAfterStore(): void
    {
        $entity = $this->mockEntity();
        $this->map->store(self::class, '1', $entity);

        self::assertTrue($this->map->has(self::class, '1'));
    }

    #[Test]
    public function removeMakesEntityUnavailable(): void
    {
        $entity = $this->mockEntity();
        $this->map->store(self::class, '1', $entity);
        $this->map->remove(self::class, '1');

        self::assertNull($this->map->get(self::class, '1'));
        self::assertFalse($this->map->has(self::class, '1'));
    }

    #[Test]
    public function resetClearsAll(): void
    {
        $this->map->store(self::class, '1', $this->mockEntity());
        $this->map->store(self::class, '2', $this->mockEntity());

        $this->map->reset();

        self::assertSame(0, $this->map->size());
    }

    #[Test]
    public function sizeTracksEntities(): void
    {
        $this->map->store('ClassA', '1', $this->mockEntity());
        $this->map->store('ClassA', '2', $this->mockEntity());
        $this->map->store('ClassB', '1', $this->mockEntity());

        self::assertSame(3, $this->map->size());
    }

    #[Test]
    public function sameClassDifferentIdAreDistinct(): void
    {
        $a = $this->mockEntity();
        $b = $this->mockEntity();
        $this->map->store(self::class, '1', $a);
        $this->map->store(self::class, '2', $b);

        self::assertSame($a, $this->map->get(self::class, '1'));
        self::assertSame($b, $this->map->get(self::class, '2'));
    }

    private function mockEntity(): Entity
    {
        return new class implements Entity {};
    }
}
