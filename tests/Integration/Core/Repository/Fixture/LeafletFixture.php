<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** The class its name leads to, Repository\LeafletFixtureRepository, is not a repository. */
#[ORM\Entity(table: 'rp_leaflets')]
final class LeafletFixture implements Entity
{
    #[ORM\Id]
    public int $id = 1;
}
