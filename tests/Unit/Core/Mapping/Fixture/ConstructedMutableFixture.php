<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Asks for its constructor and is not readonly. */
#[ORM\Entity('reports'), ORM\MapPromoted(throughConstructor: true)]
final class ConstructedMutableFixture implements Entity
{
    public function __construct(#[ORM\Id] public int $id, public string $name) {}
}
