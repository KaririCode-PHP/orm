<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A student whose removal carries over to the locker, which refers to the student, and to the sponsor, to which the student refers. */
#[ORM\Entity(table: 'students')]
final class PupilFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::HAS_ONE, targetEntity: LockerFixture::class, foreignKey: 'student_id', cascade: ['remove'])]
    public ?LockerFixture $locker = null;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: SponsorFixture::class, foreignKey: 'sponsor_id', cascade: ['remove'])]
    public ?SponsorFixture $sponsor = null;

    #[ORM\Column(name: 'sponsor_id')]
    public ?string $sponsorId = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
