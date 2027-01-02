<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

// ── FolderFixture ────────────────────────────────────────────────────

/** Soft-deletable. It persists and removes its documents; the folders in it it only persists. */
#[ORM\Entity(table: 'folders')]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class FolderFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public int $id = 0;

    /** @var iterable<DocumentFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: DocumentFixture::class, foreignKey: 'folder_id', cascade: ['persist', 'remove'])]
    public iterable $documents = [];

    /** @var iterable<FolderFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: FolderFixture::class, foreignKey: 'parent_id', cascade: ['persist'])]
    public iterable $folders = [];

    #[ORM\Column(name: 'parent_id')]
    public ?int $parentId = null;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
