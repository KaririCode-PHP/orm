<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PostRemove ───────────────────────────────────────────────────────

/** Lifecycle hook called after a successful DELETE. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PostRemove {}
