<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Persisting a student carries over to the enrollments, to the locker and to the sponsor. */
#[ORM\Entity(table: 'students')]
final class StudentFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<EnrollmentFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: EnrollmentFixture::class, foreignKey: 'student_id', cascade: ['persist'])]
    public iterable $enrollments = [];

    #[ORM\Relation(type: ORM\Relation::HAS_ONE, targetEntity: LockerFixture::class, foreignKey: 'student_id', cascade: ['persist'])]
    public ?LockerFixture $locker = null;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: SponsorFixture::class, foreignKey: 'sponsor_id', cascade: ['persist'])]
    public ?SponsorFixture $sponsor = null;

    #[ORM\Column(name: 'sponsor_id')]
    public ?string $sponsorId = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
