# ADR-024: Isolation refusals name their rule, and the scope of a repository holds

**Status:** Accepted
**Date:** 2026-12-19
**Authors:** Walmir Silva

## Context

The isolation work of #13 resolves the tenant scope before identity hits,
relation queries and writes, adds a locked outbox relay, retries a
transaction the database aborted and batches inserts. Its review against
Specification 4.8.1 found that 13 throw sites shared
`UnsafeQueryException::rejected()` and 16 shared
`TenantBoundaryException::denied()`, whatever had failed; that the codes it
added sat after the end of their ranges; and two gaps:

- a caller's specification that starts with OR joined the soft-delete,
  discriminator and scope predicates of a repository as an OR branch, so a
  query could return the rows they exclude, on any table;
- the relay caught only `\Exception`: an `\Error` of the publisher rolled the
  claim back without counting an attempt, so the relay picked the same event
  again and again, and it never became dead.

## Decision

- Each refusal of a query has its own named constructor on
  `UnsafeQueryException`, and each tenant boundary its own on
  `TenantBoundaryException`. The exception carries the case, an
  `UnsafeQueryRule` or a `TenantBreach`, so a handler branches on typed data,
  not on the message (ADR-022, E-047).
- A failure that is not a refusal of a query has its own class and a code in
  the range of its family: `RetryNotAllowedException`,
  `OutboxRowChangedException`, `MigrationInTransactionException`,
  `BatchInsertMismatchException` and `InvalidRelayAttemptsException`.
- A repository refuses a caller's specification that starts with OR, on
  every table. On a tenant-scoped table the query builder also refuses a
  leading AND. A `QueryBuilder` used on its own keeps the boolean of a
  specification.
- `OutboxRelay::poll()` returns an `OutboxDelivery`. A publisher that throws
  anything costs the event one attempt and its backoff; an `\Error` is thrown
  again once that state is committed.

## Sources

- Specification 4.8.1 §8.4, E-047, E-073 and E-074; ADR-022.
- ADR-002 (transactional outbox) and ADR-009 (global scopes).
- [docs/ORM-REVIEW.md](../ORM-REVIEW.md), the review and upgrade guide of #13.

## Consequences

- Code that matched the text of these messages matches the class, the case
  or the code instead. No released code changes: #13 was not released.
- With the behavior changes of #13 (no tenant switch inside a context or a
  transaction, no bulk writes on tenant-scoped tables, `tenant_id` mapped by
  scoped applications, a removal checks the expected version), the next
  release is 8.0.0.

## Alternatives Considered

- One constructor per class with the text as a parameter: rejected by
  ADR-022, because the text would come from the caller.
- Wrapping the caller's specification in parentheses instead of refusing a
  leading OR: `(OR …)` is not valid SQL, and dropping the OR would change the
  query without telling the caller.
- Letting an `\Error` roll the claim back: the event loops and never reaches
  dead.
