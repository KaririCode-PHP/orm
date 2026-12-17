<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

/** An embedded object with a static and a virtual property, neither of which is a column. */
final class DimensionsFixture
{
    public static int $made = 0;

    public int $area {
        get => $this->width * $this->height;
    }

    public function __construct(
        public int $width,
        public int $height,
    ) {
        ++self::$made;
    }
}
