<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Maps a column and no key. */
#[ORM\Entity(table: 'no_ids')]
final class NoIdFixture implements Entity
{
    #[ORM\Column]
    public string $name = '';
}
