<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Soft-deleted with its entries, which have a version each. */
#[ORM\Entity(table: 'logbooks')]
#[ORM\SoftDeletable(column: 'deleted_at', cascade: ['entries'])]
final class LogbookFixture implements Entity
{
    /** @var iterable<LogEntryFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: LogEntryFixture::class, foreignKey: 'logbook_id')]
    public iterable $entries = [];

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
    ) {}
}
