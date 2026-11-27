# ADR-016: Names and accessors follow Spec V4.3.3 §16 and §18

**Status:** Accepted
**Date:** 2026-10-04
**Authors:** Walmir Silva

## Context

The 4.7.0 gap analysis left two rules open: §16 forbids `*Manager` names and §18 forbids zero-argument `getX()` accessors. `EntityManager` and `SchemaManager` are market names (JPA, Doctrine), so the choice was between renaming and registering an exception. On 2026-10-04 the maintainer chose to follow the Specification: where the Specification and a convention conflict, the Specification prevails (project rule).

## Decision

1. Rule for accessors, the same one `kariricode/contract` applies (`Security\Identity` exposes data as properties and checks as methods):
   - a value fixed at construction (collaborator, configuration) is a `public readonly` property; interfaces declare it as `{ get; }`;
   - a computed or changing value is a query method named after the noun, without `get`.
2. Renames:

| Before | After | Kind |
|---|---|---|
| `EntityManager` | `Session` | class |
| `Contract\EntityManager` | `Contract\Session` | interface |
| `Schema\SchemaManager` | `Schema\SchemaComparator` | class (read-only introspection and diff) |
| `getUnitOfWork()` | `$unitOfWork` | property `{ get; }` on `Contract\Session` |
| `getTenantContext()` | `$tenantContext` | property |
| `Tests\Support\EntityManagerFactory` | `Tests\Support\SessionFactory` | test support |

3. No aliases: the package has no installable release, so the break ships as a minor version with a CHANGELOG map (ecosystem versioning rule).

## Alternatives Considered

- **Register `EntityManager` as an exception to §16.** Rejected by the maintainer; the Specification prevails.
- **`PersistenceContext` or `DbContext` instead of `Session`.** Rejected: in JPA the persistence context is the set of managed instances, not the API over it; `Context` already names `Contract\Context\ContextStorage`.
- **Virtual get hooks for every accessor.** Rejected: hooks on readonly state are forbidden (E-040), and fixed values do not need them.

## Consequences

- Breaking for code that constructs or type-hints `EntityManager`/`SchemaManager` or calls the two getters. Mechanical migration: the table above.
- §16 and §18 close in `docs/quality/QD-V433-GAP-ANALYSIS.md`.

## References

- Spec V4.3.3 §16 (no `*Manager`, `*Helper`, `*Util`) and §18 (no zero-argument `getX()`/`setX()`; use properties or interface properties `{ get; }`); E-040 (no hooks on readonly state).
- PHP 8.4 RFC "Property Hooks": interface properties; a `readonly` property satisfies `{ get; }`.
- SQLAlchemy 2.0, "Session Basics": the Session establishes all conversations with the database and holds the objects loaded during its lifespan.
- Doctrine DBAL 4.2.0, `src/Schema/Comparator.php`: compares two schemas and returns a `SchemaDiff`.
