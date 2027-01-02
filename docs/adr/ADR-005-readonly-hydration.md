# ADR-005: Readonly Hydration via Reflection

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

ARFA 1.3 P1 requires immutable state. PHP 8.4 `readonly` properties enforce this at the language level. However, readonly properties cannot be assigned after construction — a problem for ORM hydration which must set values on an already-constructed object.

## Decision

The `ReadonlyHydrator` uses `ReflectionProperty::setValue()` on uninitialised readonly properties. This is the only officially supported mechanism for framework-level hydration in PHP 8.4 — it works because `setValue()` on an uninitialised readonly property is equivalent to the first assignment.

Hydration follows a strict pipeline: `newInstanceWithoutConstructor()` → `setValue()` per column → type conversion via `TypeRegistry` → embedded VO assembly.

After hydration, the entity is treated as immutable by application code. The hydrator is the only code path allowed to write to readonly properties (ARFA 1.3 §5.3).

## Alternatives Considered

- **Constructor hydration (Cycle ORM style):** Requires entities to have constructors matching DB columns. Couples domain to persistence shape. Rejected for entities; used for ReadModel DTOs.
- **Clone-with-property-assignment:** PHP 8.4's `clone with` cannot set readonly properties. Dead end.
- **Generated proxy classes (Doctrine style):** Complex, opcache-unfriendly, harder to debug. Rejected.

## Consequences

- Entities use `readonly` properties — immutability enforced by PHP, not by convention.
- Zero proxy generation — entities are plain PHP objects.
- `ReflectionClass` is cached per class-string — first hydration incurs Reflection cost, subsequent are O(1).
- The `extract()` method (inverse of hydrate) produces DB-ready rows for snapshot comparison.

## Amendment — 8.4.0 (2027-01-01): the writes that are not the hydrator's

The rule is that only the ORM writes a readonly property of an entity, once and while it is uninitialised. The hydrator does so with the columns of a row that is read. The record named no other path, and there are two: `RelationLoader` writes a relation, and the unit of work, in an entity that it inserts, the id that a sequence or the INSERT gives and a key that the entity takes from a relation.

An entity whose readonly id came from the database can therefore not get a second row after its removal. `persist()` refuses it (ADR-018, SPEC-001 §8.5). Nor can a readonly foreign key follow a relation to another row: the flush refuses that with `PropertyNotWritableException` (5211), and ended in an `Error` of PHP before. Ignoring the relation would lose what the application asked for.
