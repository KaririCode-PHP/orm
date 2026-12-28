<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostPersist ──────────────────────────────────────────────────────

/**
 * Lifecycle callback marker: UnitOfWork calls the marked method of each
 * inserted entity after the flush transaction commits.
 *
 * The row is committed and a DB-generated id is already set. An exception
 * reaches the flush() caller but does not undo the commit; later callbacks and
 * the postFlush listeners do not run.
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
 * use KaririCode\ORM\Attribute\PostPersist;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     public bool $announced = false;
 *
 *     #[PostPersist]
 *     public function announce(): void
 *     {
 *         $this->announced = true;
 *     }
 * }
 *
 * $callbacks = (new AttributeReader())->read(Order::class)->lifecycleCallbacks;
 *
 * assert($callbacks['postPersist'] === ['announce']);
 * ```
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostPersist {}
