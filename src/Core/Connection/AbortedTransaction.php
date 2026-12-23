<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection;

use KaririCode\ORM\Exception\QueryException;

/**
 * A transaction that the database gave up while its owner still works in it.
 *
 * PostgreSQL keeps it open and refuses every statement until a rollback, and
 * a savepoint can still save the rest. InnoDB and SQLite can have rolled all
 * of it back, savepoints included, and then a statement would commit by
 * itself.
 *
 * Preconditions: built from the failure that cost the transaction.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a deadlock on MySQL is `new AbortedTransaction($failure, isGone: true)`.
 * References: ADR-026; SPEC-001 §6.1.
 *
 * @internal
 */
final readonly class AbortedTransaction
{
    public function __construct(
        public QueryException $failure,
        /** Whether the database already rolled it back, and has none open. */
        public bool $isGone,
    ) {}
}
