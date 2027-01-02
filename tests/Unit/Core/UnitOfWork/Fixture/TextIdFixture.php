<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** The database generates its id, which a driver may give as a text. */
#[ORM\Entity(table: 'text_ids')]
final class TextIdFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public int|string $id = 0;
}
