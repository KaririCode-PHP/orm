<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

/**
 * Enables convention mapping of public promoted readonly values on one entity.
 *
 * Preconditions: keep #[Id] explicit. #[Column] overrides the convention.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: `#[Entity('users'), MapPromoted]`
 * References: SPEC-001 §3.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class MapPromoted
{
    /** The opt-in constructor must be pure and reconstitute every column. */
    public function __construct(public bool $throughConstructor = false) {}
}
