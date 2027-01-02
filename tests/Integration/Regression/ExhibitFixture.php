<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\RemarkFixture;

/** A photo whose removal carries over to its remarks. */
#[ORM\Entity(table: 'photos')]
final class ExhibitFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<RemarkFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: RemarkFixture::class, foreignKey: 'remarkable_id', cascade: ['persist', 'remove'], polymorphic: true, morphType: 'remarkable_type', morphClass: 'photo')]
    public iterable $remarks = [];

    public function __construct(
        #[ORM\Column]
        public string $title,
    ) {}
}
