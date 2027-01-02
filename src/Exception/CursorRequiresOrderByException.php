<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── CursorRequiresOrderByException ───────────────────────────────────

/**
 * Cursor pagination without an ORDER BY or cursor columns.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5223 (OrmCode::CursorRequiresOrderBy).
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
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Pagination\CursorPage;
 * use KaririCode\ORM\Core\ReadModel\ReadModel;
 * use KaririCode\ORM\Core\ReadModel\ReadModelHydrator;
 * use KaririCode\ORM\Core\ReadModel\ReadModelQuery;
 * use KaririCode\ORM\Exception\CursorRequiresOrderByException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * final class OrderSummary implements ReadModel
 * {
 *     public function __construct(public int $id) {}
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $query = (new ReadModelQuery(OrderSummary::class, $db, new ReadModelHydrator()))->from('orders');
 * $cursor = CursorPage::encodeCursor(['id' => 10]);
 *
 * try {
 *     $query->cursorPaginate(20, $cursor);
 * } catch (CursorRequiresOrderByException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::CursorRequiresOrderBy->value);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class CursorRequiresOrderByException extends ValidationBase implements QueryDefinitionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::CursorRequiresOrderBy, message: $message, previous: $previous);
    }

    public static function missing(): self
    {
        return new self('Cursor pagination needs an ORDER BY (or explicit cursor columns).');
    }

    /** The pages would follow the columns, and the rows the expression: some would come twice, others never. */
    public static function expressionFirst(): self
    {
        return new self('The ORDER BY has an expression, or the alias of one, before a column; a cursor can follow columns only.');
    }
}
