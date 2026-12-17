<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Attribute\Index;
use KaririCode\ORM\Contract\Entity as EntityContract;

/** An index on a column the entity does not map. */
#[Entity(table: 'bad_index')]
#[Index(columns: ['missing'])]
final class BadIndexFixture implements EntityContract
{
    #[Id]
    public readonly int $id;
}
