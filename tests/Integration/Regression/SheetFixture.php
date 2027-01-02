<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Soft-deletable; notes the callbacks of its removals. */
#[ORM\Entity(table: 'documents')]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class SheetFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var list<string> */
    public array $calls = [];

    #[ORM\Column(name: 'folder_id')]
    public ?int $folderId = null;

    public function __construct(
        #[ORM\Column]
        public string $title,
    ) {}

    #[ORM\PreRemove]
    public function beforeRemove(): void
    {
        $this->calls[] = 'preRemove';
    }

    #[ORM\PostRemove]
    public function afterRemove(): void
    {
        $this->calls[] = 'postRemove';
    }
}
