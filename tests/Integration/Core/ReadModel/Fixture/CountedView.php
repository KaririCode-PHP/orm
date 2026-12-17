<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\ReadModel\Fixture;

use KaririCode\ORM\Core\ReadModel\ReadModel;

/** A read model whose first public property is static: the default cursor must skip it. */
final class CountedView implements ReadModel
{
    public static int $built = 0;

    public function __construct(
        public readonly int $id,
        public readonly string $title,
    ) {
        ++self::$built;
    }
}
