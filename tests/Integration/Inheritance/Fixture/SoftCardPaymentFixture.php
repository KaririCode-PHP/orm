<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;

/** A subclass declaring a soft delete of its own: only the root declares it. */
#[ORM\SoftDeletable(column: 'removed_at')]
abstract class SoftCardPaymentFixture extends PaymentFixture {}
