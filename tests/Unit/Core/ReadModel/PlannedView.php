<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\ReadModel;

use KaririCode\ORM\Core\ReadModel\ReadModel;

final readonly class PlannedView implements ReadModel
{
    public function __construct(
        public int|string $itemCode,
        public ?string $displayName = 'anonymous',
        public \stdClass $marker = new \stdClass(),
        public ?\DateTimeImmutable $createdAt = null,
    ) {}
}
