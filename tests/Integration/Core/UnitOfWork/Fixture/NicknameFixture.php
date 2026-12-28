<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\CaseInsensitiveComparator;

/** Its nickname is the same in any case; its city is not. */
#[ORM\Entity(table: 'nicknames')]
final class NicknameFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column(comparator: CaseInsensitiveComparator::class)]
        public string $nickname,
        #[ORM\Column]
        public string $city,
    ) {}
}
