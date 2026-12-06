<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

/** An abstract class of the hierarchy without mapped subclasses: it has no rows. */
abstract class DraftPaymentFixture extends PaymentFixture {}
