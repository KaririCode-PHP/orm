<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'authors')]
final class AuthorFixture implements Entity
{
    #[ORM\Relation(type: ORM\Relation::HAS_ONE, targetEntity: ProfileFixture::class, foreignKey: 'author_id')]
    public ?ProfileFixture $profile = null;

    /** @var list<BookFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: BookFixture::class, foreignKey: 'author_id')]
    public array $books = [];

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $name,
    ) {}
}
