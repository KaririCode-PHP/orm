<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── InvalidOrderDirectionException ───────────────────────────────────

/**
 * An ORDER BY direction other than ASC or DESC.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5222 (OrmCode::InvalidOrderDirection).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Query\OrderBy;
 * use KaririCode\ORM\Exception\InvalidOrderDirectionException;
 *
 * try {
 *     OrderBy::of('name', 'sideways');
 * } catch (InvalidOrderDirectionException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->direction === 'sideways');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InvalidOrderDirectionException extends ValidationBase implements QueryDefinitionException
{
    /** The order direction that was refused. */
    public private(set) string $direction = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidOrderDirection, message: $message, previous: $previous);
    }

    public static function given(string $direction): self
    {
        $failure = new self('Order direction must be ASC or DESC.');
        $failure->direction = $direction;

        return $failure;
    }
}
