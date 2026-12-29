<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── QueryDefinitionException ─────────────────────────────────────────

/**
 * A query, bulk operation or pagination defined with a value the ORM
 * refuses. One `catch` of it takes every class of its block.
 *
 * Codes 5222–5229 and 5331, family Validation: one final class per code
 * (BulkInsertNoColumnsException, CompositeKeyNotSupportedException,
 * CursorRequiresOrderByException, InvalidChunkSizeException,
 * InvalidCompositeIdException, InvalidIdentifierException,
 * InvalidOrderDirectionException, UnknownPropertyException,
 * UpsertNoConflictColumnsException), each built by its named constructors
 * (ADR-022).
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
 * use KaririCode\ORM\Core\Query\OrderBy;
 * use KaririCode\ORM\Exception\InvalidOrderDirectionException;
 * use KaririCode\ORM\Exception\QueryDefinitionException;
 *
 * try {
 *     OrderBy::of('name', 'sideways');
 * } catch (QueryDefinitionException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof InvalidOrderDirectionException);
 * ```
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface QueryDefinitionException extends OrmException {}
