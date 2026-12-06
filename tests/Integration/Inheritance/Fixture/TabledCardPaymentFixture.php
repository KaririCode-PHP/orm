<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;

/** A subclass naming a table of its own: only the root declares #[Entity]. */
#[ORM\Entity(table: 'card_payments')]
final class TabledCardPaymentFixture extends PaymentFixture {}
