<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PreRemove ────────────────────────────────────────────────────────

/**
 * Lifecycle callback marker: UnitOfWork calls the marked method of each
 * removed entity inside the flush transaction, before the DELETE or soft-
 * delete UPDATE.
 *
 * It runs for remove() only, not for forceDelete() or restore(). An exception
 * rolls the flush back.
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
 * use KaririCode\ORM\Attribute\PreRemove;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     public array $files = ['receipt.pdf'];
 *
 *     #[PreRemove]
 *     public function detachFiles(): void
 *     {
 *         $this->files = [];
 *     }
 * }
 *
 * $callbacks = (new AttributeReader())->read(Order::class)->lifecycleCallbacks;
 *
 * assert($callbacks['preRemove'] === ['detachFiles']);
 * ```
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PreRemove {}
