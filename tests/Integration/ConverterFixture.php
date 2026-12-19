<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Relation\RelationLoadMode;

#[ORM\Entity(table: 'settings')]
final class ConverterFixture implements Entity
{
    #[ORM\Id]
    public int $id;

    #[ORM\Column(type: RelationLoadMode::class)]
    public RelationLoadMode $mode;

    #[ORM\Column(type: 'unregistered')]
    public string $other;
}
