<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── PreRemove ────────────────────────────────────────────────────────

/** Lifecycle hook called before DELETE. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PreRemove {}
