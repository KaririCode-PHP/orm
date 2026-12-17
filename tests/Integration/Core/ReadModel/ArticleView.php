<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\ReadModel;

use KaririCode\ORM\Core\ReadModel\ReadModel;

final readonly class ArticleView implements ReadModel
{
    public function __construct(
        public int    $id,
        public string $title,
    ) {}
}
