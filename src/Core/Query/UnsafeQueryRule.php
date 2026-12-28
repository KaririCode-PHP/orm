<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Query;

/**
 * The rule that an UnsafeQueryException enforced: typed data for the handler.
 *
 * Preconditions: none.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Mapping\ClassMetadata;
 * use KaririCode\ORM\Core\Mapping\ColumnMetadata;
 * use KaririCode\ORM\Core\Query\QueryBuilder;
 * use KaririCode\ORM\Core\Query\UnsafeQueryRule;
 * use KaririCode\ORM\Exception\UnsafeQueryException;
 *
 * $metadata = new ClassMetadata(
 *     class: 'Order', table: 'orders', schema: 'public', rlsEnabled: false, readOnly: false,
 *     idColumn: new ColumnMetadata('id', 'id', 'int', false, true, false, false, isId: true),
 *     columns: [], relations: [], embedded: [], lifecycleCallbacks: [],
 * );
 *
 * try {
 *     (new QueryBuilder($metadata))->where('id', '= 1 OR 1 =', 1);
 * } catch (UnsafeQueryException $refused) {
 *     assert($refused->rule === UnsafeQueryRule::Operator);
 * }
 * assert(isset($refused));
 * ```
 *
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
