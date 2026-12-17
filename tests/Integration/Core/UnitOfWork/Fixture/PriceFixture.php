<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

/** A two-column value object, embedded by ListingFixture. */
final readonly class PriceFixture
{
    public function __construct(
        public int $amount,
        public string $currency,
    ) {}
}
