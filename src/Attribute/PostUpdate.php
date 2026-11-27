<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostUpdate ───────────────────────────────────────────────────────

/** Lifecycle hook called after a successful UPDATE. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostUpdate {}
