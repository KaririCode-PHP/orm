<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** The second parent of an enrollment; persisting it carries over as well. */
#[ORM\Entity(table: 'courses')]
final class CourseFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<EnrollmentFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: EnrollmentFixture::class, foreignKey: 'course_id', cascade: ['persist'])]
    public iterable $enrollments = [];

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
