<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** The version is also a mapped column: it is read once, as that column. */
#[ORM\Entity(table: 'version_columns')]
final class VersionColumnFixture implements Entity
{
    #[ORM\Id]
    public int $id = 0;

    #[ORM\Column]
    public string $name = '';

    #[ORM\Version]
    #[ORM\Column]
    public int $version = 0;
}
