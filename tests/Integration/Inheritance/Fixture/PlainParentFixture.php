<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** An entity without #[Discriminator]: a class extending it is no subclass of a hierarchy. */
#[ORM\Entity(table: 'plain_parents')]
class PlainParentFixture implements Entity
{
    #[ORM\Id]
    public readonly int $id;
}
