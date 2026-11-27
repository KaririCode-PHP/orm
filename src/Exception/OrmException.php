<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\ExceptionInterface;

// ── OrmException ─────────────────────────────────────────────────────

/**
 * Marker implemented by every exception thrown by kariricode/orm, so callers
 * can catch the whole package. Each concrete exception also implements exactly
 * one kariricode/contract family, which the application edge maps to a
 * response (Validation 422, NotFound 404, Protocol 400, Configuration and
 * Runtime 500/503).
 *
 * Error-code range: 5200–5399 (reserved for the ORM in the Database SPEC §11
 * ecosystem map; the 4.x codes 9000–9499 collided with Console, I18n,
 * Tenancy and CLI and are retired).
 *
 * @since 4.7.0 (was an abstract class extending \RuntimeException)
 */
interface OrmException extends ExceptionInterface {}
