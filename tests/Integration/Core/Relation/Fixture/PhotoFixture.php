<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Remarks point at it through remarkable_type 'photo' and remarkable_id. */
#[ORM\Entity(table: 'photos')]
final class PhotoFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<RemarkFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: RemarkFixture::class, foreignKey: 'remarkable_id', cascade: ['persist'], polymorphic: true, morphType: 'remarkable_type')]
    public iterable $remarks = [];

    public function __construct(
        #[ORM\Column]
        public string $title,
    ) {}
}
