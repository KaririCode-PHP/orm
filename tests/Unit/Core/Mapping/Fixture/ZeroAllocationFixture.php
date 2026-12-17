<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;

/** A sequence id that would hand out no ids per value. */
#[Entity(table: 'zero_allocation')]
final class ZeroAllocationFixture implements EntityContract
{
    #[Id(strategy: 'sequence', allocationSize: 0)]
    public readonly int $id;
}
