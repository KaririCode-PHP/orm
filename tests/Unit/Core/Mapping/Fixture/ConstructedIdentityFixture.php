<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Asks for its constructor and takes its id from the database afterwards. */
#[ORM\Entity('reports'), ORM\MapPromoted(throughConstructor: true)]
final readonly class ConstructedIdentityFixture implements Entity
{
    public function __construct(#[ORM\Id(strategy: 'identity')] public int $id, public string $name) {}
}
