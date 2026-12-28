<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostLoad ─────────────────────────────────────────────────────────

/**
 * Lifecycle callback marker for methods that run after an entity is loaded
 * from a row, when its mapped state is complete.
 *
 * UnitOfWork::postLoad() calls them, after the behaviors' onPostLoad(), for
 * every entity a repository hydrates (find, findAll, findOne, paginate,
 * stream) and every entity the relation loader hydrates, eagerly or when a
 * lazy ghost initializes, once the whole result is hydrated (a list read
 * after its last row, an eager load after every related entity). An entity
 * the IdentityMap already holds is not loaded again. The snapshot is taken before: a mapped property the method
 * changes is written by the next flush, as with Doctrine's postLoad.
 *
 * Preconditions: the method is public and takes no arguments; it does not
 * query through the same session while the load runs.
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
 * use KaririCode\ORM\Attribute\PostLoad;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     public array $lines = [];
 *     public int $total = 0;
 *
 *     #[PostLoad]
 *     public function warmTotal(): void
 *     {
 *         $this->total = array_sum($this->lines);
 *     }
 * }
 *
 * $callbacks = (new AttributeReader())->read(Order::class)->lifecycleCallbacks;
 *
 * assert($callbacks['postLoad'] === ['warmTotal']);
 * ```
 *
 * References: ADR-018; SPEC-001 §3.2; Doctrine ORM 3.7, Events (postLoad).
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostLoad {}
