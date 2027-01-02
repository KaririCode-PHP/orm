<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Holds a value of each kind that can be changed in place: a list, a date, an object kept as JSON and an embedded one. */
#[ORM\Entity(table: 'drafts')]
final class DraftFixture implements Entity
{
    #[ORM\Id]
    public int $id = 1;

    #[ORM\Column]
    public string $title = 'First';

    /** @var list<string> */
    #[ORM\Column]
    public array $tags = ['new'];

    public function __construct(
        #[ORM\Column]
        public \DateTimeInterface $dueAt,
        #[ORM\Column(type: 'json')]
        public \stdClass $options,
        #[ORM\Embedded(class: MarginsFixture::class, prefix: 'margin_')]
        public MarginsFixture $margins,
    ) {}
}
