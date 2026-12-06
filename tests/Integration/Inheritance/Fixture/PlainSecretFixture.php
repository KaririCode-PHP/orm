<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

/** The subclass of SecretFixture, refused for the private property it cannot see. */
final class PlainSecretFixture extends SecretFixture {}
