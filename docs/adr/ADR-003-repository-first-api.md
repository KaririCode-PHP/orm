# ADR-003: Repository-First Public API

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

Doctrine exposes `EntityManager` directly to application code, leading to fat controllers with `$em->persist()`, `$em->flush()`, and raw DQL scattered across the codebase. The EntityManager becomes a god object.

## Decision

Application code interacts with the ORM exclusively through typed repositories obtained via `EntityManager::getRepository()`. Direct `EntityManager` methods (`persist`, `remove`, `flush`) are reserved for framework-level infrastructure code.

Repositories provide the full persistence surface: `find`, `findOrFail`, `findAll`, `findOne`, `paginate`, `save`, `remove`, `count`, `withRelations`, `withTrashed`, `stream`, `findAllAs`, `onlyTrashed`.

The `RepositoryFactory` resolves repository classes by convention (`{Namespace}\Repository\{Class}Repository`) or explicit registration, falling back to `GenericRepository`.

## Alternatives Considered

- **Direct EntityManager (Doctrine style):** Familiar but leads to anemic repositories and scattered persistence logic. Rejected for application layer.
- **Active Record (Eloquent style):** Entity manages its own persistence. Violates SRP and couples domain to infrastructure. Rejected.

## Consequences

- Clear ownership: each entity has one repository with domain-specific finders.
- `GenericRepository` eliminates boilerplate for entities without custom queries.
- `EntityManager` stays lean — orchestration only, not application surface.
- Trade-off: one extra layer of indirection (`$repo->save()` vs `$em->persist()`).
