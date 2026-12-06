<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

/** A property attribute that is not the ORM's. */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class NoteFixture {}
