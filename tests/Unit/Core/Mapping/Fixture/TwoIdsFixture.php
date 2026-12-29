<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Two #[Id], where a composite key takes #[CompositeId]. */
#[ORM\Entity(table: 'two_ids')]
final class TwoIdsFixture implements Entity
{
    #[ORM\Id]
    public int $first = 1;

    #[ORM\Id]
    public int $second = 2;
}
