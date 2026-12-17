<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'books')]
final class BookFixture implements Entity
{
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: AuthorFixture::class, foreignKey: 'author_id')]
    public ?AuthorFixture $author = null;

    /** @var list<TagFixture> */
    #[ORM\Relation(type: ORM\Relation::MANY_TO_MANY, targetEntity: TagFixture::class, pivotTable: 'book_tags', pivotForeignKey: 'book_id', pivotRelatedKey: 'tag_id')]
    public array $tags = [];

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column(name: 'author_id')]
        public ?int $authorId,
        #[ORM\Column]
        public string $title,
    ) {}
}
