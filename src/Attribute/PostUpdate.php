<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostUpdate ───────────────────────────────────────────────────────

/**
 * Lifecycle callback marker: UnitOfWork calls the marked method of each
 * updated entity after the flush transaction commits.
 *
 * Only entities that were changed get the call. An exception reaches the
 * flush() caller but does not undo the commit; later callbacks and the
 * postFlush listeners do not run.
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
 *     #[PostUpdate]
 *     public function forgetCachedTotals(): void { $this->totals = null; }
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostUpdate {}
