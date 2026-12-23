# ADR-026: A transaction that the database gave up takes no more statements

**Status:** Accepted
**Date:** 2026-12-23
**Authors:** Walmir Silva

## Context

A database can end a transaction while the work goes on. InnoDB rolls all of
it back on a deadlock, and MariaDB also when a row changed since the snapshot
of the transaction. SQLite does it for `OR ROLLBACK`. From there on each
statement commits by itself. PDO learns that only from the next answer: right
after the error, `inTransaction()` still says true. The connection relied on
it and noticed nothing. Seen with 8.2.1 on MariaDB 10.11:

- what the work wrote after a deadlock stayed, also when the work failed;
- a deadlock in a flush of `transactional()` found its savepoint gone. A
  `RollbackFailedException` hid the deadlock from `retryTransaction()`, and the
  connection kept its depth, so the next transactions of that worker committed
  statement by statement.

PostgreSQL gives up a transaction at any failure. It keeps it open, refuses
every statement, and answers a COMMIT by rolling back, which PDO does not
report. A work that had swallowed a failure got a `commit()` that returned,
and its `afterCommit()` callbacks ran for rows that were never there.

## Decision

- After a statement fails inside a transaction, the connection finds out what
  it cost:
  - PostgreSQL: every error of the server costs the transaction. An error of
    PDO itself, which has no driver code, does not;
  - MySQL and MariaDB: the answer to one `SELECT 1` tells. It is asked only
    after a statement that reads or writes data. Before one that changes the
    schema MySQL commits what is open, also when that one fails, so nothing was
    rolled back and nothing changes here;
  - other databases: `PDO::inTransaction()` tells.
- Until the rollback that ends it, no statement is sent. Each one fails with
  `QueryException::inAbortedTransaction()`, SQLSTATE 25P02, whose previous
  exception is the failure that cost the transaction. `inTransaction()` stays
  true, so each owner still ends its own level.
- `commit()` rolls back and fails with `CommitFailedException::byDatabase()`.
  No `afterCommit()` callback runs.
- `rollBack()` sends nothing for a transaction that is gone, and the
  connection serves the next one. On PostgreSQL a savepoint still saves the
  rest, as before.

## Sources

- MySQL 8.4 Reference Manual, [InnoDB Error Handling](https://dev.mysql.com/doc/refman/8.4/en/innodb-error-handling.html)
  and [Statements That Cause an Implicit Commit](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html).
- MariaDB, [Error 1020](https://mariadb.com/docs/server/reference/error-codes/mariadb-error-codes-1000-to-1099/e1020):
  the whole transaction is rolled back, with SQLSTATE HY000.
- SPEC-001 §6.1 and §6.3; ADR-013 and ADR-025.

## Consequences

- A failure inside a transaction costs one round trip more on MySQL and
  MariaDB. A transaction without failures costs what it did.
- `retryTransaction()` replays a deadlock in a flush on MySQL and MariaDB. One
  that the work swallows is not replayed: its caller gets the refusal of the
  next statement or of the commit, with the deadlock as its previous exception.
- On PostgreSQL, a work that swallows a failure and commits gets an exception
  where it got a rollback without a word.
- The connection sees only what goes through it. A statement on a PDO handle
  that the application shares with it can still commit by itself.
- On MySQL and MariaDB a deadlock in another kind of statement goes unnoticed
  as before, for example in a `SET` whose value is a locking subquery.
- A savepoint saves nothing from a deadlock on MySQL and MariaDB. The whole
  work has to be replayed.

## Alternatives Considered

- Turning autocommit off during each transaction on MySQL. It would also cover
  a shared handle, but costs round trips in every transaction, and what was
  written after the rollback could still commit without what came before.
- Trusting SQLSTATE class 40. MariaDB reports a row that changed with HY000,
  and a deadlock of a statement that changes the schema comes after its
  implicit commit.
- Quarantining the connection (ADR-025). The outcome is known here, so the
  connection stays usable.
