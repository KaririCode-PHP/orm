<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Tenancy;

/**
 * The tenant boundary that a TenantBoundaryException kept: typed data for the handler.
 *
 * Preconditions: none.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: `$failure->breach === TenantBreach::EmptyTenant`
 * References: ADR-022 (typed failure data), ADR-024.
 *
 * @api
 */
enum TenantBreach
{
    case EmptyTenant;
    case SwitchWithinContext;
    case SwitchInTransaction;
    case ScopeNotFresh;
    case EntityOfAnotherTenant;
    case InsertForAnotherTenant;
    case TenantColumnUnmapped;
    case ScopedWriteMissed;
    case RelationAcrossTenants;
    case RawSqlOnScopedTable;
    case StaleObject;
    case ContextAlreadyBound;
    case MapOfAnotherTenant;
    case BulkOnScopedTable;
}
