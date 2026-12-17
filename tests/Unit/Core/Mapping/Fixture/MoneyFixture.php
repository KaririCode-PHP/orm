<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

final readonly class MoneyFixture
{
    public function __construct(public int $amount, public string $currency) {}
}
