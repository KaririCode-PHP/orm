# ADR-002: Transactional Outbox for Domain Events

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

Domain events produced by aggregate roots must be published reliably. Two-phase commit between the database and a message broker (Kafka, RabbitMQ) is fragile and adds latency. Polling a separate events table outside the transaction creates a window where the entity is committed but the event is lost.

## Decision

Write domain events to an `orm_outbox` table within the same database transaction as the entity changes. A separate relay process reads unprocessed rows and publishes them to the event bus, then marks them as processed.

Events are drained from `AggregateRoot::drainDomainEvents()` after all INSERTs/UPDATEs/DELETEs and before COMMIT. The `OutboxWriter` issues a single multi-row INSERT with dialect-aware upsert-ignore for idempotent insertion.

## Alternatives Considered

- **Dual-write (DB + broker in same request):** If the broker write fails after DB commit, the event is lost. If it succeeds but DB rolls back, a phantom event is published. Rejected.
- **CDC (Change Data Capture):** Debezium or similar. Powerful but requires infrastructure external to the ORM. Out of scope for V4.x.
- **Synchronous in-process dispatch:** No delivery guarantee after process crash. Acceptable only as a secondary mechanism via `DomainEventPublisher`.

## Consequences

- At-least-once delivery guarantee without distributed transactions.
- Events and entity changes are atomic — if the TX rolls back, events vanish.
- Relay latency adds milliseconds of delay between commit and publish.
- Consumer-side idempotency is required (event_id is unique per event).
