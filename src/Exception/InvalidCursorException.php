<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ProtocolException as ProtocolBase;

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
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Pagination\CursorPage;
 * use KaririCode\ORM\Exception\InvalidCursorException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * try {
 *     CursorPage::decodeCursor('not-a-cursor');
 * } catch (InvalidCursorException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::MalformedCursor->value);
 * ```
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §9.3.
 *
 * @since 4.7.0
 *
 * @api
 */
final class InvalidCursorException extends ProtocolBase implements OrmException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MalformedCursor, message: $message, previous: $previous);
    }

    /** The cursor is client input and is never echoed (E-047). */
    public static function malformed(): self
    {
        return new self('Pagination cursor is malformed, tampered with or incomplete.');
    }
}
