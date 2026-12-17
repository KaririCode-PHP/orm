<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/**
 * Every attribute AttributeReader reads, declared out of the usual order:
 * a column before the id, relations and embedded objects between columns.
 */
#[ORM\Entity(table: 'shelf_products', schema: 'shop')]
#[ORM\Cacheable(region: 'products', ttl: 900)]
#[ORM\SoftDeletable(column: 'removed_at', cascade: ['reviews'])]
#[ORM\Discriminator(column: 'kind', map: ['book' => ShelfProductFixture::class])]
final class ShelfProductFixture implements Entity
{
    #[ORM\Column(name: 'display_name')]
    public string $displayName = '';

    /** @var list<ReviewFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: ReviewFixture::class)]
    public array $reviews = [];

    #[ORM\Id(strategy: 'identity', sequenceName: 'shelf_products_seq')]
    #[ORM\Column(name: 'product_uuid', type: 'uuid')]
    public readonly string $productId;

    #[ORM\Embedded(class: MoneyFixture::class, prefix: 'price_')]
    public ?MoneyFixture $price = null;

    #[ORM\Column(type: 'json', nullable: true, insertable: false, updatable: false, generated: true, comparator: CaseInsensitiveComparator::class)]
    public ?string $unitLabel = null;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: ShelfFixture::class, foreignKey: 'shelf_ref')]
    public ?ShelfFixture $shelf = null;

    #[ORM\Embedded(class: MoneyFixture::class, prefix: 'cost_', nullable: true)]
    public ?MoneyFixture $cost = null;

    #[ORM\Version(column: 'row_version')]
    public int $revision = 0;

    #[ORM\Column(name: 'removed_at', nullable: true)]
    public ?\DateTimeImmutable $removedAt = null;

    #[ORM\PrePersist]
    public function stamp(): void {}

    #[ORM\PostLoad]
    public function warm(): void {}

    #[ORM\PostLoad]
    public function index(): void {}
}
