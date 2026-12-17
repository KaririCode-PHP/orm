<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema\Fixture;

/** A value object embedded as address_street and address_zip. */
final readonly class AddressFixture
{
    public function __construct(
        public string $street,
        public ?string $zip = null,
    ) {}
}
