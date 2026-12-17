<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\EndToEnd\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Core\Behavior\Timestampable;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'articles')]
#[ORM\SoftDeletable(column: 'deleted_at')]
#[Timestampable]
final class ArticleFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Version]
    public int $version = 0;

    #[ORM\Column(name: 'created_at', nullable: true)]
    public ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(name: 'updated_at', nullable: true)]
    public ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Column]
        public string $title,
        #[ORM\Column]
        public string $status,
    ) {}
}
