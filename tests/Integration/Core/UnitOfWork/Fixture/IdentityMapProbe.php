<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Core\Behavior\Behavior;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\ClassMetadata;

/** Notes in a receipt's trail whether receipt 3, the last row, was hydrated when the receipt's postLoad ran. */
final class IdentityMapProbe implements Behavior
{
    public function __construct(private readonly IdentityMap $identityMap) {}

    #[\Override]
    public function onPrePersist(Entity $entity, ClassMetadata $meta): void {}

    #[\Override]
    public function onPreUpdate(Entity $entity, ClassMetadata $meta): void {}

    #[\Override]
    public function onPostLoad(Entity $entity, ClassMetadata $meta): void
    {
        if ($entity instanceof ReceiptFixture) {
            $entity->trail[] = $this->identityMap->get(ReceiptFixture::class, 3) !== null ? 'last row hydrated' : 'last row pending';
        }
    }
}
