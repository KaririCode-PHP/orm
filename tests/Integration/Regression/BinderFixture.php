<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

// ── BinderFixture ────────────────────────────────────────────────────

/** A folder that is soft-deleted with its documents, and persists them. */
#[ORM\Entity(table: 'folders')]
#[ORM\SoftDeletable(column: 'deleted_at', cascade: ['documents'])]
final class BinderFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<DocumentFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: DocumentFixture::class, foreignKey: 'folder_id', cascade: ['persist'])]
    public iterable $documents = [];

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
