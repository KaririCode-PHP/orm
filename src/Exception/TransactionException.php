<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── TransactionException ─────────────────────────────────────────────

/**
 * A transaction or advisory lock the connection could not open, end or
 * keep. One `catch` of it takes every class of its block.
 *
 * Codes 5231–5234 and 5236, family Runtime: one final class per code
 * (AdvisoryLockNotAcquiredException, CommitFailedException,
 * NoActiveTransactionException, ReconnectInsideTransactionException,
 * RollbackFailedException), each built by its named constructors (ADR-022).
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
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Exception\NoActiveTransactionException;
 * use KaririCode\ORM\Exception\TransactionException;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 *
 * try {
 *     $db->rollBack();
 * } catch (TransactionException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof NoActiveTransactionException);
 * ```
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface TransactionException extends OrmException {}
