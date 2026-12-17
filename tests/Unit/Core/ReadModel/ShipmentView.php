<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\ReadModel;

use KaririCode\ORM\Core\ReadModel\ReadModel;

/** A read model with a date and an untyped-by-the-hydrator array (the default arm). */
final readonly class ShipmentView implements ReadModel
{
    /** @param list<string> $tags */
    public function __construct(
        public \DateTimeImmutable $shippedAt,
        public array $tags = [],
    ) {}
}
