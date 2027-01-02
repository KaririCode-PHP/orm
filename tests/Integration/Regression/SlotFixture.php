<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A place on a shelf, known by two columns and only marked when it is removed. */
#[ORM\Entity(table: 'slots')]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class SlotFixture implements Entity
{
    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\CompositeId(name: 'shelf_id', type: 'int')]
        public readonly int $shelfId,
        #[ORM\CompositeId(name: 'position', type: 'int')]
        public readonly int $position,
    ) {}
}
