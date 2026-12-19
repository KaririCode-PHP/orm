<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Query;

/**
 * The rule that an UnsafeQueryException enforced: typed data for the handler.
 *
 * Preconditions: none.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: `$failure->rule === UnsafeQueryRule::Operator`
 * References: ADR-022 (typed failure data), ADR-024.
 *
 * @api
 */
enum UnsafeQueryRule
{
    case Operator;
    case ColumnExpression;
    case BindingCollision;
    case ScopeWideningSpecification;
    case UpsertColumns;
    case BulkOnVersionedEntity;
    case BulkOnMixedEntities;
}
