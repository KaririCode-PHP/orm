<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Its id is 0 until the database generates one. */
#[ORM\Entity(table: 'default_ids')]
final class DefaultIdFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public int $id = 0;
}
