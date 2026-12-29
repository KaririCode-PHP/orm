<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A key of two columns, one of them under another name than its property. */
#[ORM\Entity(table: 'rp_shelf_lines')]
final class ShelfLineFixture implements Entity
{
    /** @var list<MemoFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: MemoFixture::class, foreignKey: 'star_count')]
    public array $memos = [];

    public function __construct(
        #[ORM\CompositeId(name: 'shelf_code', type: 'string')]
        public readonly string $shelf,
        #[ORM\CompositeId(name: 'position', type: 'int')]
        public readonly int $position,
        #[ORM\Column]
        public int $quantity = 0,
    ) {}
}
