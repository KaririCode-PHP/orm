<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PreUpdate ────────────────────────────────────────────────────────

/** Lifecycle hook called before UPDATE. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PreUpdate {}
