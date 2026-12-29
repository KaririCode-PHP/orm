<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

// ── Timestampable ────────────────────────────────────────────────────

/**
 * Opts an entity into TimestampableBehavior: names the properties that
 * receive the current time on INSERT (both) and UPDATE (the updated one).
 *
 * Preconditions: the names are PHP property names, of mutable
 * ?\DateTimeImmutable properties; a name the class lacks is skipped
 * silently.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Behavior\Timestampable;
 * use KaririCode\ORM\Core\Behavior\TimestampableBehavior;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders'), Timestampable]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 *     public ?DateTimeImmutable $createdAt = null;
 *     public ?DateTimeImmutable $updatedAt = null;
 * }
 *
 * $order = new Order();
 * (new TimestampableBehavior())->onPrePersist($order, (new AttributeReader())->read(Order::class));
 *
 * assert($order->createdAt !== null && $order->createdAt === $order->updatedAt);
 * ```
 *
 * References: SPEC-001 §3.3.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Timestampable
{
    public function __construct(
        public readonly string $createdAtProperty = 'createdAt',
        public readonly string $updatedAtProperty = 'updatedAt',
    ) {}
}
