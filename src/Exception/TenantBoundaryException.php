<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;
use KaririCode\ORM\Core\Tenancy\TenantBreach;

/**
 * The requested operation cannot guarantee tenant isolation; $breach says
 * which boundary it would cross.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Tenancy\TenantBreach;
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 * use KaririCode\ORM\Exception\TenantBoundaryException;
 *
 * $context = new TenantContext();
 * $context->set('acme');
 *
 * try {
 *     $context->set('globex');   // one request, one tenant
 * } catch (TenantBoundaryException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->breach === TenantBreach::SwitchWithinContext);
 * ```
 *
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class TenantBoundaryException extends RuntimeBase implements TenancyException
{
    private function __construct(
        public readonly TenantBreach $breach,
        string $message,
    ) {
        parent::__construct(errorCode: OrmCode::TenantBoundary, message: $message);
    }

    public static function emptyTenant(): self
    {
        return new self(TenantBreach::EmptyTenant, 'The tenant id is empty.');
    }

    public static function switchWithinContext(): self
    {
        return new self(TenantBreach::SwitchWithinContext, 'This context already belongs to another tenant; start a new request or call resetForRequest().');
    }

    public static function switchInTransaction(): self
    {
        return new self(TenantBreach::SwitchInTransaction, 'The tenant cannot change inside a transaction.');
    }

    public static function scopeNotFresh(): self
    {
        return new self(TenantBreach::ScopeNotFresh, 'forTenant() opens a scope only outside a transaction, with no pending work and no active tenant.');
    }

    public static function entityOfAnotherTenant(): self
    {
        return new self(TenantBreach::EntityOfAnotherTenant, 'The entity belongs to another tenant than the current one.');
    }

    public static function insertForAnotherTenant(): self
    {
        return new self(TenantBreach::InsertForAnotherTenant, 'The entity to insert carries the tenant id of another tenant.');
    }

    public static function tenantColumnUnmapped(): self
    {
        return new self(TenantBreach::TenantColumnUnmapped, 'A tenant-scoped entity must map its tenant_id column.');
    }

    public static function scopedWriteMissed(): self
    {
        return new self(TenantBreach::ScopedWriteMissed, 'The tenant-scoped write matched no row of the current tenant.');
    }

    public static function relationAcrossTenants(): self
    {
        return new self(TenantBreach::RelationAcrossTenants, 'A relation would load the rows of another tenant.');
    }

    public static function rawSqlOnScopedTable(): self
    {
        return new self(TenantBreach::RawSqlOnScopedTable, 'Raw SQL cannot run on a tenant-scoped repository; it would skip the tenant predicate.');
    }

    public static function staleObject(): self
    {
        return new self(TenantBreach::StaleObject, 'The object comes from a request that has ended; load it again.');
    }

    public static function contextAlreadyBound(): self
    {
        return new self(TenantBreach::ContextAlreadyBound, 'The identity map is bound to another tenant context.');
    }

    public static function mapOfAnotherTenant(): self
    {
        return new self(TenantBreach::MapOfAnotherTenant, 'The identity map holds the objects of another tenant.');
    }

    public static function bulkOnScopedTable(): self
    {
        return new self(TenantBreach::BulkOnScopedTable, 'Bulk writes cannot run on a tenant-scoped table; write through the session.');
    }
}
