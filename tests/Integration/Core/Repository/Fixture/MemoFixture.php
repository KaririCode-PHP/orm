<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Has a repository of its own, found by its name: Repository\MemoFixtureRepository. */
#[ORM\Entity(table: 'rp_memos')]
#[ORM\SoftDeletable]
final class MemoFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Column]
        public string $body,
        #[ORM\Column(name: 'star_count')]
        public int $starCount = 0,
    ) {}
}
