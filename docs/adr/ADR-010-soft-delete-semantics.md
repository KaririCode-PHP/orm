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
- Cascade soft-delete reaches the entities that the named relations hold. A lazy collection is read for it; an `array` or `has_one` that nobody loaded holds none, and its rows stay.
- `restore()` and `forceDelete()` are atomic with all other pending UoW changes.
- The deletion timestamp is computed in PHP and bound as a parameter (not the SQL `NOW()` function), keeping soft-delete portable across PostgreSQL, MySQL, and SQLite and guaranteeing the in-memory stamp matches the persisted value.
- The soft-delete column property MUST be mutable (not `readonly`) because the ORM re-stamps it in-memory after the UPDATE.

## Amendment — 8.4.0 (2027-01-01): whose children a removal reaches, and what restore() brings back

**Only the entity's own children.** A collection that was read before a child went to another parent holds it still, and the cascade deleted or marked that child with the parent it had left. Whether it did depended on whether anyone had read the collection. Now the cascade of a soft delete, and that of `remove()` and `forceDelete()`, leaves a child whose key names another row (SPEC-001 §8.4). Two alternatives were left out: reading the collection again before a removal would lose the changes that are in memory, and refusing the removal would fail where the meaning is clear.

**A lazy collection is read.** Earlier versions of this record said that the cascade triggers no lazy load. Since `LazyCollection` exists (5.0.0) it does: iterating the property reads it, as the cascade of a remove does. That is kept, because the children of a parent that nobody looked at would stay visible without it.

**`restore()` needs the row.** It brings back what a soft delete marked. For an entity whose row a flush deleted it sent an UPDATE that met no row, or the row that had the id by then. It is refused now with `EntityNotFoundByIdException` (5241) when it is called; `persist()` gives such an entity a new row.

**A marked entity has its row.** After the flush the session took such an entity for one without a row. `persist()` inserted a second row, deleted from its birth, or failed on an id that was taken or `readonly`. `restore()` took the mark off and lost what had changed since the removal. `withTrashed()` gave the object detached, and a change to it was lost as well. Now the session knows the row for as long as the object lives: `persist()`, `save()`, `restore()` and a read manage the entity again, and its changes go to its own row (SPEC-001 §8.5). It stays deleted until `restore()`. Three alternatives were left out:

- `persist()` restores the entity. Many applications call it out of habit, and that would make a deleted row visible.
- The entity stays managed after the flush. Removed entities stop being tracked (ADR-014), and a soft delete would be an exception that `stateOf()` shows.
- `persist()` refuses the entity. A collection that gains it, or a new parent that holds it, would make the flush fail.

An entity whose row was deleted for good gets a new row that is not deleted, although the object may have the mark of its last removal still.

**A child that is deleted already.** The cascade marked it again, so `deleted_at` told when its parent was deleted, its version went up, and `postRemove` ran a second time. The moment of a deletion is what the audit trail of this record is for, so the cascade leaves such a child, and what it holds, as it is. `remove()` of the child itself still marks it once more: the application asks for that by name.

**The second-level cache.** The children that a soft delete marks are evicted with their parent. Only the parent was evicted before, so `find()` in another session still gave a deleted child.
