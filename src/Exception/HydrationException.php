<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── HydrationException ───────────────────────────────────────────────

/**
 * A row the hydrator cannot turn into an entity. One `catch` of it takes
 * every class of its block.
 *
 * Codes 5211–5215, family Runtime: one final class per code
 * (PropertyNotWritableException, TypeConversionFailedException,
 * UnknownEnumCaseException, UnknownTypeException,
 * ValueNotConvertibleException), each built by its named constructors
 * (ADR-022).
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace; messages never repeat request data (E-047).
 *
 * Thread-safety: an interface; no state.
 *
 * Side effects: none.
 *
 * Example: `try { ... } catch (HydrationException $e) { $log->error($e->getMessage()); }`
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface HydrationException extends OrmException {}
