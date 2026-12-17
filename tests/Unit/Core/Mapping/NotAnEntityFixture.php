<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping;

use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;

#[Entity(table: 'loose')]
final class NotAnEntityFixture
{
    #[Id]
    public string $id = '';
}
