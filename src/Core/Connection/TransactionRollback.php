<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\RollbackFailedException;

/**
 * Preserves the initiating failure when cleanup of a transaction also fails.
 *
 * Preconditions: the caller owns the transaction boundary it is unwinding.
 * Thread-safety: stateless; the connection is confined to its owner.
 * Side effects: rolls back one active transaction level when needed.
 * Example: a failed flush rolls back its own savepoint before rethrowing.
 * References: ADR-013; SPEC-001 §4.1.
 *
 * @internal
 */
final class TransactionRollback
{
    public static function afterFailure(DatabaseConnection $connection, \Throwable $original): void
    {
        if (!$connection->inTransaction()) {
            return;
        }

        try {
            $connection->rollBack();
        } catch (\Throwable $cleanup) {
            throw RollbackFailedException::afterFailure($original, $cleanup);
        }
    }
}
