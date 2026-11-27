<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PrePersist ───────────────────────────────────────────────────────

/** Lifecycle hook called before INSERT. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PrePersist {}
