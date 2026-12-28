<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PrePersist ───────────────────────────────────────────────────────

/**
 * Lifecycle callback marker: UnitOfWork calls the marked method of each new
 * entity inside the flush transaction, before the INSERTs.
 *
 * It runs after the behaviors (Timestampable, Blameable) and the preFlush
 * listeners, so a property it sets is written by the INSERT; an exception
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
 * use KaririCode\ORM\Attribute\PrePersist;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     public string $title = 'Invoice';
 *     public string $slug = '';
 *
 *     #[PrePersist]
 *     public function assignSlug(): void
 *     {
 *         $this->slug = strtolower($this->title);
 *     }
 * }
 *
 * $callbacks = (new AttributeReader())->read(Order::class)->lifecycleCallbacks;
 *
 * assert($callbacks['prePersist'] === ['assignSlug']);
 * ```
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PrePersist {}
