<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;

/** A strategy #[Id] does not know. */
#[Entity(table: 'unknown_strategy')]
final class UnknownIdStrategyFixture implements EntityContract
{
    #[Id(strategy: 'auto')]
    public readonly int $id;
}
