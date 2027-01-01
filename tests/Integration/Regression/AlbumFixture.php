<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\RemarkFixture;

/** Its relation names the type that remarks store; no morph map has it. */
#[ORM\Entity(table: 'albums')]
final class AlbumFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<RemarkFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: RemarkFixture::class, foreignKey: 'remarkable_id', cascade: ['persist'], polymorphic: true, morphType: 'remarkable_type', morphClass: 'album')]
    public iterable $remarks = [];

    public function __construct(
        #[ORM\Column]
        public string $title,
    ) {}
}
