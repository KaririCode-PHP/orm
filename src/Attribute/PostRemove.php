<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostRemove ───────────────────────────────────────────────────────

/**
 * Lifecycle callback marker: UnitOfWork calls the marked method of each
 * removed entity after the flush transaction commits.
 *
 * It runs for remove() only, soft or hard, not for forceDelete(). An exception
 * reaches the flush() caller but does not undo the commit.
 *
 * Preconditions: the method is public and takes no arguments; an entity may
 * mark several, called in declaration order.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none of its own; the method's are the entity's.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\PostRemove;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     public ?int $slot = 4;
 *
 *     #[PostRemove]
 *     public function releaseSlot(): void
 *     {
 *         $this->slot = null;
 *     }
 * }
 *
 * $callbacks = (new AttributeReader())->read(Order::class)->lifecycleCallbacks;
 *
 * assert($callbacks['postRemove'] === ['releaseSlot']);
 * ```
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostRemove {}
