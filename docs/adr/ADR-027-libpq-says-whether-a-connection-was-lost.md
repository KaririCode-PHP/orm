# ADR-027: libpq says whether a PostgreSQL connection was lost

**Status:** Accepted
**Date:** 2026-12-23
**Authors:** Walmir Silva

## Context

A connection that is lost after a statement was sent leaves its result
unknown, so the connection is quarantined (ADR-025). It recognised a loss by
the SQLSTATE class 08, by driver codes of MySQL and by a list of texts. On
PostgreSQL that failed in both directions. Seen with 8.2.1 on PostgreSQL 16:

- The server answers a statement with a missing parameter with 08P01, and
  one over a foreign table whose own server is away with 08001. Both came over
  a connection that went on, and the ORM threw it away. Every later call of
  that worker failed until it opened another one.
- A connection over SSL that is cut fails with SQLSTATE HY000 and the text "SSL
  SYSCALL error: EOF detected", which is not in the list. The ORM reported an
  `INSERT` as failed, and the server had stored its row.

## Decision

On PostgreSQL a connection is lost when libpq says so: the attribute
`PDO::ATTR_CONNECTION_STATUS` is "Bad connection.". The SQLSTATE and the text of
the failure decide nothing there. Asking takes no round trip. The other
databases keep the codes and the texts, because their drivers have no such
status.

## Sources

- PostgreSQL, [Connection Status Functions](https://www.postgresql.org/docs/18/libpq-status.html):
  a synchronous connection is `CONNECTION_OK` or `CONNECTION_BAD`, and a
  communications failure makes it the second.
- PostgreSQL, [Error Codes](https://www.postgresql.org/docs/18/errcodes-appendix.html),
  class 08.
- pgsql-bugs, [BUG #5837](https://postgresql.org/message-id/1950.1295754244%40sss.pgh.pa.us):
  `PQexec` reads to the end, so it finds the loss.
- php-src, `ext/pdo_pgsql/pgsql_driver.c`: the text of the attribute is the same
  in PHP 8.4, 8.5 and the development branch.

## Consequences

- A missing parameter fails alone, with 08P01. Inside a transaction it costs
  what any failure costs on PostgreSQL (ADR-026).
- A cut connection over SSL is quarantined, and its statement fails with 08007.
  A COMMIT raises `CommitFailedException` with `outcomeUnknown`, which was hidden
  behind a `RollbackFailedException`.
- PDO runs statements with `PQexec` and its kin. Its unbuffered mode of PHP 8.5
  does not, so there a loss can show only at the next statement. The ORM does
  not turn that mode on.

## Alternatives Considered

- Taking 08P01 out of the class: a foreign table would still cost the
  connection, and SSL would still hide a loss.
- More texts in the list: they change with SSL, with the version and with the
  language of the process.
- A `SELECT 1` after each failure: one round trip more, and a transaction that
  was given up refuses it.
