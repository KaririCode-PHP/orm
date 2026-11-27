# ADR-010: Soft-Delete with Cascade and Restore

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

Hard deletes destroy audit trail and break foreign key references. Domain requirements often demand "delete" that is reversible and visible to admins.

## Decision

Entities with `#[SoftDeletable]` use `UPDATE SET deleted_at = NOW()` instead of `DELETE`. The attribute accepts optional `cascade` — a list of relation property names whose loaded entities are soft-deleted atomically.

Three operations:

- `remove()` — respects `#[SoftDeletable]`, issues soft-delete or hard-delete accordingly.
- `restore()` — sets `deleted_at = NULL`, runs inside the flush TX.
- `forceDelete()` — bypasses soft-delete, issues real `DELETE`.

`AbstractRepository` appends `WHERE deleted_at IS NULL` automatically. `withTrashed()` returns a clone that includes soft-deleted rows. `onlyTrashed()` returns only deleted rows.

## Alternatives Considered

- **Hard-delete only (no soft-delete):** Simplest but destroys audit trail. Rejected for domain entities that need recoverability.
- **Separate archive table:** Moves deleted rows to a shadow table. Preserves referential integrity of the main table but complicates restore. Rejected — UPDATE is simpler and atomic.
- **Status column instead of timestamp:** `is_deleted BOOLEAN` provides no "when" information. Rejected — timestamp is strictly more informative.

## Consequences

- Soft-delete is declarative — a single attribute on the entity class.
- Cascade soft-delete only touches already-loaded relations — no lazy-load triggers.
- `restore()` and `forceDelete()` are atomic with all other pending UoW changes.
- The deletion timestamp is computed in PHP and bound as a parameter (not the SQL `NOW()` function), keeping soft-delete portable across PostgreSQL, MySQL, and SQLite and guaranteeing the in-memory stamp matches the persisted value.
- The soft-delete column property MUST be mutable (not `readonly`) because the ORM re-stamps it in-memory after the UPDATE.
