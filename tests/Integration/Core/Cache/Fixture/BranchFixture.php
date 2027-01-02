<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Cache\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Gets another id when it is persisted again after its row was deleted. */
#[ORM\Entity(table: 'branches')]
#[ORM\Cacheable(region: 'reference', ttl: 60)]
final class BranchFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public int $id = 0;

    public function __construct(
        #[ORM\Column]
        public string $city,
    ) {}
}
