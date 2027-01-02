<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

/** An embedded object that can be changed in place. */
final class MarginsFixture
{
    public function __construct(public int $top, public int $side) {}
}
