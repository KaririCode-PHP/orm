<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Core\Behavior\Behavior;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Mapping\ClassMetadata;

/** Marks its onPostLoad() call in a ReceiptFixture's trail. */
final class TrailBehavior implements Behavior
{
    #[\Override]
    public function onPrePersist(Entity $entity, ClassMetadata $meta): void {}

    #[\Override]
    public function onPreUpdate(Entity $entity, ClassMetadata $meta): void {}

    #[\Override]
    public function onPostLoad(Entity $entity, ClassMetadata $meta): void
    {
        if ($entity instanceof ReceiptFixture) {
            $entity->trail[] = 'behavior';
        }
    }
}
