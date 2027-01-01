<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

/** An id that is an object: two of the same digits are the same id. */
final readonly class AccountNumber
{
    public function __construct(public string $digits) {}
}
