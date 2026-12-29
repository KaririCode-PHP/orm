<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Shared by every tenant. */
#[ORM\Entity(table: 'wt_labels')]
final class LabelFixture implements Entity
{
    /** @var list<ScopedPostFixture> */
    #[ORM\Relation(type: ORM\Relation::MANY_TO_MANY, targetEntity: ScopedPostFixture::class, pivotTable: 'wt_post_labels', pivotForeignKey: 'label_id', pivotRelatedKey: 'post_id')]
    public array $posts = [];

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $name,
    ) {}
}
