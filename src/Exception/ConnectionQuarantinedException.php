<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── ConnectionQuarantinedException ───────────────────────────────────

/**
 * A quarantined connection refuses every call: a transport failure after a
 * statement or a COMMIT was sent left its outcome unknown, so the connection
 * dropped its handle instead of retrying blindly.
 *
 * Family Runtime; code 5282.
 *
 * Preconditions: raised by every call after the quarantine, reconnect() and
 * ensureConnected() included; the call that caused it raised a QueryException
 * with SQLSTATE 08007 or CommitFailedException::outcomeUnknown().
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Exception\CommitFailedException;
 * use KaririCode\ORM\Exception\ConnectionQuarantinedException;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->beginTransaction();
 * $db->execute('ROLLBACK');   // ended behind the connection's back: the COMMIT's outcome is unknown
 * try {
 *     $db->commit();
 * } catch (CommitFailedException) {
 * }
 *
 * try {
 *     $db->fetchOne('SELECT 1');
 * } catch (ConnectionQuarantinedException $refused) {
 * }
 * assert(isset($refused));
 * assert(!$db->ping());
 * ```
 *
 * References: ADR-022, ADR-025; SPEC-001 §6.1.
 *
 * @api
 */
final class ConnectionQuarantinedException extends RuntimeBase implements OrmException
{
    private function __construct()
    {
        parent::__construct(
            errorCode: OrmCode::ConnectionQuarantined,
            message: 'The connection is quarantined after a result it could not confirm; open a new connection.',
        );
    }

    public static function afterUnconfirmedResult(): self
    {
        return new self();
    }
}
