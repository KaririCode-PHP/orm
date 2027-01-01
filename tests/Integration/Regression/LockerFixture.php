<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Has the key of its student and no reference to it. */
#[ORM\Entity(table: 'lockers')]
final class LockerFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Column(name: 'student_id')]
    public ?int $studentId = null;

    public function __construct(
        #[ORM\Column]
        public string $label,
    ) {}
}
