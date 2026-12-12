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
 *     #[PreRemove]
 *     public function detachFiles(): void { $this->attachments = []; }
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PreRemove {}
