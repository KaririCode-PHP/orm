<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

/** Refused: SealedVaultFixture hides a mapped property from it. */
final class DeepVaultFixture extends SealedVaultFixture {}
