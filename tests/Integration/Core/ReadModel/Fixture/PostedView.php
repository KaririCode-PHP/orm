<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\ReadModel\Fixture;

use KaririCode\ORM\Core\ReadModel\ReadModel;

/** Its first property, the default cursor, is a date with another name than its column. */
final readonly class PostedView implements ReadModel
{
    public function __construct(
        public \DateTimeImmutable $postedAt,
        public int $id,
    ) {}
}
