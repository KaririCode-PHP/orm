<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PreUpdate ────────────────────────────────────────────────────────

/**
 * Lifecycle callback marker: UnitOfWork calls the marked method of each
 * changed entity inside the flush transaction, before the UPDATEs.
 *
 * Only entities whose mapped state changed get the call; the change set is
 * computed again afterwards, so a property it sets is written too. An
 * exception rolls the flush back.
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
 * use KaririCode\ORM\Attribute\PreUpdate;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     public string $email = 'Ana@Example.com';
 *
 *     #[PreUpdate]
 *     public function normalizeEmail(): void
 *     {
 *         $this->email = strtolower($this->email);
 *     }
 * }
 *
 * $callbacks = (new AttributeReader())->read(Order::class)->lifecycleCallbacks;
 *
 * assert($callbacks['preUpdate'] === ['normalizeEmail']);
 * ```
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PreUpdate {}
