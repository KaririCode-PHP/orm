<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── RepositoryException ──────────────────────────────────────────────

/**
 * A repository the ORM cannot build for an entity. One `catch` of it takes
 * every class of its block.
 *
 * Codes 5311–5312, family Configuration: one final class per code
 * (EntityClassNotFoundException, InvalidRepositoryClassException), each
 * built by its named constructors (ADR-022).
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace; messages never repeat request data (E-047).
 *
 * Thread-safety: an interface; no state.
 *
 * Side effects: none.
 *
 * Example: `try { ... } catch (RepositoryException $e) { $log->error($e->getMessage()); }`
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface RepositoryException extends OrmException {}
