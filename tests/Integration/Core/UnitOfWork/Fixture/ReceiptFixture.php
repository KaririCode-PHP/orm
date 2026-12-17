<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Records each post-load step in $trail and normalizes its currency on load. */
#[ORM\Entity(table: 'receipts')]
final class ReceiptFixture implements Entity
{
    /** @var list<string> not mapped: TrailBehavior and recordLoad() append to it */
    public array $trail = [];

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: ReceiptFixture::class, foreignKey: 'parent_id')]
    public ?ReceiptFixture $parent = null;

    /** @var list<ReceiptFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: ReceiptFixture::class, foreignKey: 'parent_id')]
    public array $children = [];

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $currency,
        #[ORM\Column(name: 'parent_id')]
        public ?int $parentId = null,
    ) {}

    #[ORM\PostLoad]
    public function recordLoad(): void
    {
        $this->trail[] = 'callback';
        $this->currency = strtoupper($this->currency);
    }
}
