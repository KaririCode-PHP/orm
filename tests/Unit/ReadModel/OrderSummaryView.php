<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\ReadModel;

use KaririCode\ORM\ReadModel\ReadModel;

final readonly class OrderSummaryView implements ReadModel
{
    public function __construct(
        public string $id,
        public string $status,
        public int    $itemCount = 0,
        public float  $total     = 0.0,
    ) {}
}
