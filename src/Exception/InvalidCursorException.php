<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Protocol;

// ── InvalidCursorException ───────────────────────────────────────────

/**
 * A client-supplied pagination cursor is malformed, forged or incomplete: bad
 * base64url or JSON, or missing a cursor column.
 *
 * Family Protocol; code 5230.
 *
 * Preconditions: the message never repeats the cursor; map it to HTTP 400.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$orders->paginate(null, 20, 'not-a-cursor')` throws malformed().
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §9.3.
 *
 * @since 4.7.0
 */
final class InvalidCursorException extends \RuntimeException implements OrmException, Protocol
{
    /** The cursor is client input and is never echoed (E-047). */
    public static function malformed(): self
    {
        return new self('Pagination cursor is malformed, tampered with or incomplete.', 5230);
    }
}
