<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\ReadModel;

use KaririCode\ORM\Core\ReadModel\ReadModel;

final class EmptyView implements ReadModel
{
    public string $label;

    public function __construct()
    {
        $this->label = 'constructed';
    }
}
