<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Protocol;

// ── InvalidCursorException ───────────────────────────────────────────

/**
 * A client-supplied pagination cursor is malformed, forged or incomplete.
 *
 * Family: Contract\Exception\Protocol (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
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
