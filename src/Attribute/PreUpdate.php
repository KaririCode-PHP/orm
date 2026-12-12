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
 *     #[PreUpdate]
 *     public function normalizeEmail(): void { $this->email = strtolower($this->email); }
 *
 * References: SPEC-001 §3.2, §4.1.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PreUpdate {}
