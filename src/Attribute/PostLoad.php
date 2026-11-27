<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostLoad ─────────────────────────────────────────────────────────

/** Lifecycle hook called after an entity is hydrated from the DB. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostLoad {}
