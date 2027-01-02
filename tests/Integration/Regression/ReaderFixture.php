<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Persisting and removing a reader carry over to the volumes, which are deleted while the reader is only marked. */
#[ORM\Entity(table: 'readers')]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class ReaderFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<VolumeFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: VolumeFixture::class, foreignKey: 'reader_id', cascade: ['persist', 'remove'])]
    public iterable $volumes = [];

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
