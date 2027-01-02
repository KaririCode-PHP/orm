<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Soft-deletable. Removing it carries over to its sheets, which are marked, and its slips, which are deleted. */
#[ORM\Entity(table: 'folders')]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class TrayFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<SheetFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: SheetFixture::class, foreignKey: 'folder_id', cascade: ['remove'])]
    public iterable $sheets = [];

    /** @var iterable<SlipFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: SlipFixture::class, foreignKey: 'folder_id', cascade: ['remove'])]
    public iterable $slips = [];

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
