# ADR-025: An unconfirmed result quarantines the connection, and events wait for the outermost commit

**Status:** Accepted
**Date:** 2026-12-19
**Authors:** Walmir Silva

## Context

A transport failure after a statement or a COMMIT was sent leaves its
outcome unknown: the server may have applied it. The retry policy reconnected
and ran the statement again outside a transaction, so a write could be
applied twice, and a COMMIT that failed this way was reported as failed
though it may have been applied. Releasing or rolling back a savepoint changed
the transaction depth before the database answered, so a failure left no
state to unwind. Aggregates handed their events to the flush by draining
them, so a rolled-back flush lost them, and the outbox ignored a replayed
event even when its payload differed.

#16 fixed these. Its review against Specification 4.8.1 found that a
quarantined connection, and a factory that returns no usable PDO, raised
`ConnectionException::connectionFailed()` with a word in place of the DSN,
and that `$dsn` held the DSN with its credentials.

## Decision

- After a statement or a COMMIT was sent, a transport failure quarantines the
  connection: it drops its PDO handle, runs the discard callbacks and refuses
  every later call, `reconnect()` included, with
  `ConnectionQuarantinedException` (5282). The statement raises a
  `QueryException` with SQLSTATE 08007, the COMMIT
  `CommitFailedException::outcomeUnknown()`. Nothing is retried: the caller
  opens a new connection and reconciles by a durable ID.
- A failure before a statement is sent is still retried outside a
  transaction, as the retry policy says.
- Releasing or rolling back a savepoint changes the depth only after the
  database answers. `TransactionRollback` rolls back the boundary its owner
  opened; if that fails too, `RollbackFailedException::afterFailure()` keeps
  the initiating failure as the previous exception.
- `TransactionalAggregateRoot` keeps its events pending until the outermost
  commit acknowledges them; a connection that implements
  `KeyedCommitCallbacks` stages each event once per transaction.
- The outbox stores a replayed event once when its ID, type and JSON data
  match, and otherwise raises `OutboxEventConflictException` (5240), which
  rolls the flush back.
- `ConnectionException::invalidNativeHandle()` reports a factory that returns
  no PDO or one inside a transaction, and `$dsn` holds the redacted DSN.

## Sources

- Specification 4.8.1 §8.4 and E-047; ADR-022.
- SPEC-001 §4.1, §6.1 and §6.3.
- ADR-002 (transactional outbox) and ADR-013 (the connection contract).

## Consequences

- A worker no longer gets a transparent retry once a statement was sent: it
  discards the session and opens a new connection. `Session::forTenant()`
  pings before each request, so an idle connection that died is replaced
  before the request starts.
- A COMMIT the server rejected after ending the transaction, such as a
  deferred constraint on PostgreSQL, is reported as unknown and quarantines
  the connection, though the server rolled it back. That is the cost of never
  reporting a commit as a rollback.
- The public API only grows, so the release is 8.1.0.

## Alternatives Considered

- Retrying a dropped statement: a write the server applied runs twice.
- Reporting a failed COMMIT as a rollback: a commit the server applied is
  submitted again.
- Reconnecting a quarantined connection in place: code that holds the old
  session would carry on as if the unknown outcome had not happened.
