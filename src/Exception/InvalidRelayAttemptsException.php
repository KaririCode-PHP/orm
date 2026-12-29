<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── InvalidRelayAttemptsException ────────────────────────────────────

/**
 * The outbox relay was built with a number of attempts outside its range.
 *
 * Preconditions: thrown before the operation changes anything it refuses.
 * Thread-safety: immutable once built.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Outbox\OutboxRelay;
 * use KaririCode\ORM\Exception\InvalidRelayAttemptsException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 *
 * try {
 *     new OutboxRelay($db, maxAttempts: 0);
 * } catch (InvalidRelayAttemptsException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::InvalidRelayAttempts->value);
 * ```
 *
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class InvalidRelayAttemptsException extends ValidationBase implements QueryDefinitionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidRelayAttempts, message: $message, previous: $previous);
    }

    public static function outOfRange(): self
    {
        return new self('maxAttempts of the outbox relay must be from 1 to 100.');
    }
}
