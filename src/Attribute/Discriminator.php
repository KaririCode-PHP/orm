<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Discriminator ────────────────────────────────────────────────────

/**
 * Declares Single Table Inheritance discriminator metadata.
 *
 * The parent entity carries this attribute listing all concrete child classes.
 * Child classes do not repeat it.
 *
 * @example
 *   #[Discriminator(column: 'type', map: ['email' => EmailEvent::class])]
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Discriminator
{
    /** @param array<string, class-string> $map */
    public function __construct(
        public readonly string $column,
        public readonly array $map,
    ) {}
}
