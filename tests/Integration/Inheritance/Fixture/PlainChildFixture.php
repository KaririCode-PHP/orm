<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;

/** An entity of its own table that extends another entity. */
#[ORM\Entity(table: 'plain_children')]
final class PlainChildFixture extends PlainParentFixture {}
