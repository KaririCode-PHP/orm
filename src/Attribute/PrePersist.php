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
 *     #[PrePersist]
 *     public function assignSlug(): void { $this->slug = Slug::of($this->title); }
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PrePersist {}
