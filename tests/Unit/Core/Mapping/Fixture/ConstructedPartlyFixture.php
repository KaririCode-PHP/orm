<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Asks for its constructor, one parameter of which no column fills. */
#[ORM\Entity('reports'), ORM\MapPromoted(throughConstructor: true)]
final readonly class ConstructedPartlyFixture implements Entity
{
    public function __construct(#[ORM\Id] public int $id, public \Closure $onRead) {}
}
