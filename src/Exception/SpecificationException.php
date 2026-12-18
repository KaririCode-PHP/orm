<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── SpecificationException ───────────────────────────────────────────

/**
 * A specification on a field or with a value the entity does not support.
 * One `catch` of it takes every class of its block.
 *
 * Codes 5301–5302, family Validation: one final class per code
 * (InvalidSpecificationValueException,
 * UnsupportedSpecificationFieldException), each built by its named
 * constructors (ADR-022).
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace; messages never repeat request data (E-047).
 *
 * Thread-safety: an interface; no state.
 *
 * Side effects: none.
 *
 * Example: `try { ... } catch (SpecificationException $e) { $log->error($e->getMessage()); }`
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface SpecificationException extends OrmException {}
