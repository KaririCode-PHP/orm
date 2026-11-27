<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostPersist ──────────────────────────────────────────────────────

/** Lifecycle hook called after a successful INSERT. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostPersist {}
