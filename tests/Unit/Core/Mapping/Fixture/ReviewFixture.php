<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'reviews')]
final class ReviewFixture implements Entity
{
    #[ORM\Id]
    public int $id = 0;
}
