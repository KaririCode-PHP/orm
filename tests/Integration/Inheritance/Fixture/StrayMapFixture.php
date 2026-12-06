<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A root whose map names a class outside its hierarchy. */
#[ORM\Entity(table: 'strays')]
#[ORM\Discriminator(column: 'kind', map: ['customer' => CustomerFixture::class])]
abstract class StrayMapFixture implements Entity
{
    #[ORM\Id]
    public readonly int $id;
}
