<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

// ── DocumentFixture ──────────────────────────────────────────────────

/** Soft-deletable and versioned, with an id that the database generates. Refers to its folder, and leaves that alone. */
#[ORM\Entity(table: 'documents')]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class DocumentFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public int $id = 0;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: FolderFixture::class, foreignKey: 'folder_id')]
    public ?FolderFixture $folder = null;

    #[ORM\Column(name: 'folder_id')]
    public ?int $folderId = null;

    #[ORM\Version]
    public int $version = 0;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Column]
        public string $title,
    ) {}
}
