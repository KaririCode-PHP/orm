<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostLoad ─────────────────────────────────────────────────────────

/**
 * Lifecycle callback marker meant to run after an entity is hydrated.
 *
 * AttributeReader records the marked methods in ClassMetadata, but nothing
 * calls them yet: neither ReadonlyHydrator nor the repositories fire
 * postLoad. Initialize derived state lazily instead.
 *
 * Preconditions: the method is public and takes no arguments.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `#[PostLoad] public function warmTotals(): void { ... }` (recorded, not called)
 *
 * References: SPEC-001 §3.2; QD-V433-COMPLIANCE (findings).
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostLoad {}
