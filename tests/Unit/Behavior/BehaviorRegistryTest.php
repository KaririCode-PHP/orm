<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Behavior;

use KaririCode\ORM\Behavior\Behavior;
use KaririCode\ORM\Behavior\BehaviorRegistry;
use KaririCode\ORM\Behavior\Timestampable;
use KaririCode\ORM\Behavior\TimestampableBehavior;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use PHPUnit\Framework\TestCase;

// ── BehaviorRegistryTest ─────────────────────────────────────────────

final class BehaviorRegistryTest extends TestCase
{
    public function testIsEmptyWhenNoBehaviorsRegistered(): void
    {
        $registry = new BehaviorRegistry();
        self::assertTrue($registry->isEmpty());
    }

    public function testIsNotEmptyAfterRegister(): void
    {
        $registry = new BehaviorRegistry();
        $registry->register($this->createMock(Behavior::class));
        self::assertFalse($registry->isEmpty());
    }

    public function testRunPrePersistCallsAllBehaviors(): void
    {
        $registry = new BehaviorRegistry();
        $b1 = $this->createMock(Behavior::class);
        $b2 = $this->createMock(Behavior::class);

        $entity = $this->createMock(Entity::class);
        $meta   = $this->makeMetadata();

        $b1->expects($this->once())->method('onPrePersist')->with($entity, $meta);
        $b2->expects($this->once())->method('onPrePersist')->with($entity, $meta);

        $registry->register($b1);
        $registry->register($b2);
        $registry->runPrePersist($entity, $meta);
    }

    public function testTimestampableBehaviorStampsCreatedAtAndUpdatedAt(): void
    {
        $behavior = new TimestampableBehavior();
        $entity   = new #[Timestampable] class implements Entity {
            public ?\DateTimeImmutable $createdAt = null;
            public ?\DateTimeImmutable $updatedAt = null;
        };

        $before = new \DateTimeImmutable();
        $behavior->onPrePersist($entity, $this->makeMetadata($entity::class));
        $after = new \DateTimeImmutable();

        self::assertNotNull($entity->createdAt);
        self::assertNotNull($entity->updatedAt);
        self::assertGreaterThanOrEqual($before->getTimestamp(), $entity->createdAt->getTimestamp());
        self::assertLessThanOrEqual($after->getTimestamp(), $entity->createdAt->getTimestamp());
    }

    public function testTimestampableBehaviorOnlyStampsUpdatedAtOnUpdate(): void
    {
        $behavior = new TimestampableBehavior();
        $original = new \DateTimeImmutable('2020-01-01');

        $entity = new #[Timestampable] class implements Entity {
            public ?\DateTimeImmutable $createdAt = null;
            public ?\DateTimeImmutable $updatedAt = null;
        };
        $ref = new \ReflectionClass($entity);
        $ref->getProperty('createdAt')->setValue($entity, $original);

        $behavior->onPreUpdate($entity, $this->makeMetadata($entity::class));

        self::assertSame($original, $entity->createdAt);   // unchanged
        self::assertNotNull($entity->updatedAt);             // stamped
        self::assertNotSame($original, $entity->updatedAt); // bumped
    }

    public function testBehaviorIgnoresEntityWithoutAttribute(): void
    {
        $behavior = new TimestampableBehavior();
        $entity   = $this->createMock(Entity::class);
        $meta     = $this->makeMetadata();

        // Should not throw — just a no-op
        $behavior->onPrePersist($entity, $meta);
        $behavior->onPreUpdate($entity, $meta);

        $this->addToAssertionCount(1);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function makeMetadata(string $class = Entity::class): ClassMetadata
    {
        return new ClassMetadata(
            class:              $class,
            table:              'test',
            schema:             'public',
            rlsEnabled:         false,
            readOnly:           false,
            idColumn:           new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true),
            columns:            [],
            relations:          [],
            embedded:           [],
            lifecycleCallbacks: [],
        );
    }
}
