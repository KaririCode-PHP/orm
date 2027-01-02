<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Besides the id that the database generates it has a version, which no insertable column maps. */
#[ORM\Entity(table: 'drafts')]
final class DraftFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Version]
    public int $version = 0;
}
