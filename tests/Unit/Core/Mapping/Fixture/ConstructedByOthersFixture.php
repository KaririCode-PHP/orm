<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Asks for its constructor, which does not take every mapped property by its name. */
#[ORM\Entity('reports'), ORM\MapPromoted(throughConstructor: true)]
final readonly class ConstructedByOthersFixture implements Entity
{
    #[ORM\Column]
    public string $name;

    public function __construct(#[ORM\Id] public int $id, string $title)
    {
        $this->name = $title;
    }
}
