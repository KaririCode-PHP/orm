<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Behavior\Timestampable;

/** A child of a student and of a course, with everything that an update sets off: version, timestamp, audit row and callbacks. */
#[ORM\Entity(table: 'enrollments')]
#[ORM\Auditable(table: 'enrollment_audit')]
#[Timestampable]
final class EnrollmentFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: CourseFixture::class, foreignKey: 'course_id')]
    public ?CourseFixture $course = null;

    #[ORM\Column(name: 'student_id')]
    public ?int $studentId = null;

    #[ORM\Column(name: 'course_id')]
    public ?int $courseId = null;

    #[ORM\Version]
    public int $version = 0;

    #[ORM\Column(name: 'updated_at', nullable: true)]
    public ?\DateTimeImmutable $updatedAt = null;

    /** @var list<string> the lifecycle callbacks run on this instance, in order; not mapped */
    public array $calls = [];

    /** What the callback before an update takes as course; not mapped */
    public ?CourseFixture $nextCourse = null;

    /** Whether that callback clears the course instead; not mapped */
    public bool $leavesCourse = false;

    public function __construct(
        #[ORM\Column]
        public string $term,
    ) {}

    #[ORM\PreUpdate]
    public function beforeUpdate(): void
    {
        $this->calls[] = 'preUpdate';
        $this->course  = $this->leavesCourse ? null : $this->nextCourse ?? $this->course;
    }

    #[ORM\PostUpdate]
    public function afterUpdate(): void
    {
        $this->calls[] = 'postUpdate';
    }
}
