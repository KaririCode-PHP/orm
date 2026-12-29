<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

/** Filled through its constructor: "colour" and "size" are not columns of the table. */
final readonly class MemoCard
{
    public function __construct(
        public int $id,
        public int $starCount,
        public string $colour = 'yellow',
        public ?string $size = null,
    ) {}
}
