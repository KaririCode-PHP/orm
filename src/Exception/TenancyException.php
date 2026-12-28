<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── TenancyException ─────────────────────────────────────────────────

/**
 * A tenant-scoped operation without a tenant, or a tenant the database
 * could not activate. One `catch` of it takes every class of its block.
 *
 * Codes 5271–5272, family Runtime: one final class per code
 * (MissingTenantContextException, RlsActivationFailedException), each built
 * by its named constructors (ADR-022).
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace; messages never repeat request data (E-047).
 *
 * Thread-safety: an interface; no state.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 * use KaririCode\ORM\Exception\MissingTenantContextException;
 * use KaririCode\ORM\Exception\TenancyException;
 *
 * try {
 *     (new TenantContext())->require();
 * } catch (TenancyException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof MissingTenantContextException);
 * ```
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface TenancyException extends OrmException {}
