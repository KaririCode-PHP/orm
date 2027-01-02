# SPEC-001: KaririCode\ORM Component Specification

**Version:** 8.3.0 | **ARFA:** 1.3 | **Spec:** V4.11.0
**Date:** 2026-12-28
**Authors:** Walmir Silva

---

## 1. Overview

KaririCode\ORM is a PHP 8.4+ Object-Relational Mapper built on ARFA 1.3 principles. It provides attribute-driven entity mapping, Unit of Work with optimistic locking, cursor-based pagination, multi-tenant isolation (a tenant predicate on every database, plus PostgreSQL RLS), CQRS read-model projections, transactional outbox for domain events, and soft-delete with cascade.

The runtime dependencies are the PDO extension, kariricode/contract, kariricode/exception, kariricode/console and the PSR-3, PSR-16 and PSR-20 interfaces. Portable across PostgreSQL, MySQL, and SQLite via the Dialect abstraction.

## 2. Architecture

```
┌──────────────────────────────────────────────────────────────────┐
│                        Application Layer                         │
│  Repository<T>  ·  Specification  ·  ReadModelQuery<T>           │
├──────────────────────────────────────────────────────────────────┤
│                       Orchestration Layer                        │
│  Session  ·  RepositoryFactory  ·  ScopeRegistry                 │
├──────────────────────────────────────────────────────────────────┤
│                        Persistence Layer                         │
│  UnitOfWork  ·  IdentityMap  ·  SnapshotComparer  ·  ChangeSet   │
│  RelationCascade  ·  SequenceGenerator  ·  EntityCache           │
├──────────────────────────────────────────────────────────────────┤
│                         Hydration Layer                          │
│  ReadonlyHydrator  ·  TypeRegistry  ·  TypeConverter             │
├──────────────────────────────────────────────────────────────────┤
│                          Mapping Layer                           │
│  AttributeReader  ·  MetadataRegistry  ·  ClassMetadata          │
│  DiscriminatorMetadata  ·  IndexMetadata  ·  MorphMap            │
├──────────────────────────────────────────────────────────────────┤
│                          Relation Layer                          │
│  RelationLoader  ·  LazyCollection  ·  PHP 8.4 lazy ghosts       │
├──────────────────────────────────────────────────────────────────┤
│                         Connection Layer                         │
│  Connection  ·  TenantConnectionFactory  ·  TenantStrategy       │
├──────────────────────────────────────────────────────────────────┤
│                           Schema Layer                           │
│  SchemaComparator  ·  MigrationGenerator  ·  MigrationExecutor   │
│  EntityGenerator  ·  Dialect (PostgreSQL · MySQL · SQLite)       │
└──────────────────────────────────────────────────────────────────┘
```

### 2.1 Integration

| Seam | What the ORM takes | Default |
|------|--------------------|---------|
| Clock (PSR-20) | `ClockInterface` in `TimestampableBehavior`, `AuditableBehavior`, `UnitOfWork` (the soft-delete stamp), `MigrationGenerator`, `SecondLevelCache`, `ArrayQueryCache` | `UtcClock` |
| Logging (PSR-3) | `ApplicationLogQueryLogger` as the connection's `QueryLogger` | none |
| Cache (PSR-16) | `SharedEntityCache` (§11.1), `SharedQueryCache` (§11.2) | `NullCache`, `NullQueryCache` |
| Events (PSR-14) | `new DomainEventPublisher($dispatcher->dispatch(...))`, a flush listener | — |
| Container | `OrmServiceProvider` (kariricode/contract `DI\ServiceProvider`) binds the stack as singletons; it uses a bound PSR-20 clock, PSR-3 logger, PSR-16 cache and `UserContext`; a binding of the wrong type is 5361 | — |

The boundary with kariricode/database (ADR-020): the DBAL owns connectivity, the ORM owns mapping, the unit of work and the DDL its schema tooling writes; an implementation of `DatabaseConnection` over a DBAL connection is the path onto the DBAL once it offers an after-commit callback and per-transaction tenant activation.

## 3. Entity Mapping

### 3.1 Attributes

| Attribute | Target | Purpose |
|-----------|--------|---------|
| `#[Entity]` | Class | Marks ORM-managed entity; declares table, schema, rlsEnabled (tenant-scoped on every driver, §6.2), readOnly |
| `#[Id]` | Property | Primary key; strategy: assigned, identity, sequence (§4.5); sequenceName, allocationSize; another strategy is refused (5341) |
| `#[CompositeId]` | Property | Composite PK component; repeatable |
| `#[Column]` | Property | Maps property to DB column; type, nullable, insertable, updatable, generated, comparator |
| `#[Relation]` | Property | Declares relationship: has_one, has_many, belongs_to, many_to_many; `fetch` eager or lazy (§8.1, §8.2), `cascade` persist and remove (§8.4), polymorphic with a morph map (§8.3) |
| `#[Embedded]` | Property | Embeds a value object as prefixed columns, read, written and compared by the schema tooling |
| `#[SoftDeletable]` | Class | Enables soft-delete; column, cascade |
| `#[Version]` | Property | Optimistic locking version counter |
| `#[Cacheable]` | Class | Second-level cache region and TTL (null takes the region's); `find()` reads through it and flushes evict (§11.1); refused on a tenant-scoped entity (5344) |
| `#[Auditable]` | Class | Change-log persistence; table, withActor |
| `#[Discriminator]` | Class | Single Table Inheritance on the hierarchy's root: column, map of values to classes (§3.4) |
| `#[Index]` | Class | Database index on mapped columns (5345 otherwise); name (default `{table}_{columns}_idx`/`_uniq`, hashed past 63 characters), unique, type; created by the schema tooling |

**Type inference.** When `#[Column]` or `#[Id]` omit `type:`, the TypeRegistry key is inferred from the property's PHP type (`Core\Mapping\PropertyTypeResolver`): int, float, bool, array → json, DateTimeInterface → datetime_immutable, enum → its FQCN, otherwise string — the typed-property default mapping of Doctrine ORM 2.9+.

### 3.2 Lifecycle Callbacks

| Attribute | Timing |
|-----------|--------|
| `#[PrePersist]` | Before INSERT |
| `#[PostPersist]` | After INSERT |
| `#[PreUpdate]` | Before UPDATE |
| `#[PostUpdate]` | After UPDATE |
| `#[PreRemove]` | Before DELETE |
| `#[PostRemove]` | After DELETE |
| `#[PostLoad]` | After an entity is loaded from a row (repository reads, `stream()`, eager and lazy relations), behaviors' `onPostLoad()` first, once the whole result is hydrated; not again for an IdentityMap hit; a mapped property it changes is written by the next flush |

### 3.3 Behaviors

| Behavior | Attribute | Action |
|----------|-----------|--------|
| `TimestampableBehavior` | `#[Timestampable]` | Sets createdAt on INSERT, updatedAt on INSERT + UPDATE |
| `BlameableBehavior` | `#[Blameable]` | Sets createdBy/updatedBy from `UserContext` |
| `AuditableBehavior` | `#[Auditable]` | Writes JSONB change-log row inside flush TX |

### 3.4 Single Table Inheritance

A root class carrying `#[Entity]` and `#[Discriminator(column, map)]` maps a class hierarchy to its one table, as Doctrine's single table inheritance does. A subclass declares neither attribute: it takes the root's table, schema, row security, `#[SoftDeletable]` and `#[Cacheable]`, and maps its own properties and the inherited ones; it may declare `#[Auditable]`, `#[Index]`, relations and callbacks of its own.

| Concern | Behaviour |
|---------|-----------|
| Core\Hydration | A row is hydrated as the class its discriminator value names (`MetadataRegistry::forRow()`); a value the map lacks is 5349 |
| Queries | A query for a class adds `{column} IN (...)` over the values of the class and its subclasses, the root's included, on every read path: `find()`, lists, `count()`, `stream()`, `onlyTrashed()`, relation loads and lazy ghosts. A row of a value the map lacks is never read |
| Core\Identity | The IdentityMap and the second-level cache key a row by the root, so a row has one instance whichever class finds it; `find()` of a class the row is not returns null, as Doctrine's `find()` does |
| Writes | An INSERT, `BulkOperator::insert()` and `upsert()` write the value of the entity's class; the value is never updated |
| Relations | A lazy `belongs_to` whose target class has mapped subclasses loads eagerly, since a ghost has one class (Doctrine loads such a target eagerly too); a `belongs_to` to a leaf class gets a ghost, which a row of another value does not fill (`EntityNotFoundException`); a reference the IdentityMap holds as another class is left null, as Doctrine's `getReference()` answers |
| Core\Schema | `SchemaComparator` compares the hierarchy once, through its root: the discriminator column, every class's columns, nullable when a subclass declares them (Doctrine's SchemaTool does the same), and every class's `#[Index]` |

Refused when the metadata is read: a map entry outside the hierarchy or a concrete class without a value (5206), a parent class that keeps a mapped property private, which reflection hides from its subclasses (5350), and a subclass, or a class between it and the root, that declares `#[Entity]`, `#[Discriminator]`, `#[SoftDeletable]` or `#[Cacheable]` (5351).

## 4. Unit of Work

### 4.1 Flush Pipeline

```
0. Foreign keys take the side of their relation that changed (§8.4)
   Dirty set = managed entities whose snapshot differs, or with a key that waits
   for the id of an INSERT of this flush (computed BEFORE behaviors)
   Nothing to write → return (no transaction; tracking kept intact)
1. BehaviorRegistry: runPrePersist (new) / runPreUpdate (dirty only)
2. FlushListenerRegistry: firePreFlush (abortable)
3. BEGIN TRANSACTION
4. Entity lifecycle: prePersist / preUpdate (dirty only) / preRemove
5. INSERTs (version = 0 when #[Version]; identity PK read back via lastInsertId;
   an entity with no column to fill is a row of defaults)
6. UPDATEs (the keys that waited, then minimal columns via ChangeSet, WHERE version = :v)
7. DELETEs / soft-deletes (bound timestamp) / force-deletes / restores; a row goes
   after those that refer to it, and the database decides on a cycle
8. AggregateRoot: drainDomainEvents → OutboxWriter
9. COMMIT
10. Success: commitState() — inserted/updated/restored stay MANAGED with a fresh
    snapshot; removed/force-deleted are untracked (ADR-014)
    Failure: rollBack (only if still in a transaction) + UoW and IdentityMap cleared
--- after the outermost COMMIT (DatabaseConnection::afterCommit(): at once for a
    flush of its own, after the outer COMMIT inside Session::transactional(),
    never after a rollback) ---
11. Second-level cache: evict the rows of updated, removed, restored and
    force-deleted #[Cacheable] entities, and of those that a soft delete reached
12. Entity lifecycle: postPersist / postUpdate (dirty only) / postRemove
13. FlushListenerRegistry: firePostFlush, with the domain events step 8 wrote
```

`DomainEventPublisher` is a flush listener: registered with `Session::addFlushListener()`, it dispatches the events of each flush after the outermost commit, so a rolled-back flush publishes nothing (the outbox remains the durable channel, ADR-002).

**Replay and conflicting event IDs.** Give each immutable event a globally unique ID within its outbox. Repeating the ID with the same type and JSON data is idempotent for storage. A different type or payload is an `OutboxEventConflictException` (5240); the flush rolls back and the original durable row is not overwritten. JSON object keys may be reordered, including on storage by a database JSON column. JSON array order and scalar types matter. A duplicate that is not visible to the current transaction is not treated as a match. Direct calls to `OutboxWriter::writeAll()` require an active transaction; roll it back if not verified. Publication remains at least once; consumers must still deduplicate.

### 4.2 Dirty Detection

`SnapshotComparer` extracts the entity's current DB-mapped state and compares it against the snapshot taken at hydration time. Only changed columns appear in the `ChangeSet`, producing minimal UPDATE statements.

For Value Object columns, optional `ValueObjectComparator` implementations resolve the VO reference-equality false-positive problem (a new `Money(100, 'BRL')` from identical data would appear "changed" via `===`).

### 4.3 Optimistic Locking

UPDATE appends `WHERE version = :expected` and `SET version = version + 1`. If `rowCount() === 0`, `OptimisticLockException` is thrown with entity class, ID, and expected version.

The `#[Version]` property is always hydrated from the DB (the `AttributeReader` synthesizes a non-updatable column for it even without an explicit `#[Column]`), so the in-memory version reflects the persisted value. The property MUST be mutable (not `readonly`): the UoW increments it in-memory after each UPDATE, and PHP forbids `readonly` properties from declaring a default value.

### 4.4 Entity States

`UnitOfWork::stateOf()` and `Session::stateOf()` return an `EntityState`: `New` (persisted, not flushed), `Managed` (loaded or flushed; a pending restore included), `Removed` (removed or force-deleted, not flushed) or `Detached` (never persisted, deleted and flushed, streamed, or reset).

Until the flush the last call on an entity decides. `persist()`, `save()` and `restore()` take back a `remove()` or `forceDelete()` that is not flushed, and with it the removals that only its cascade scheduled; a related entity removed by name stays removed. An entity with a row is then managed again and its changes are an UPDATE, one without a row is inserted. `persist()` inserts nothing for an entity that was read or flushed, nor for a reference that was not read yet, whose row it reads. An entity whose row a flush deleted is detached; §8.5 says how it gets another. One that a soft delete marked is detached as well, until it is persisted, saved, restored or read again. It has its row still.

### 4.5 Sequence Ids

`#[Id(strategy: 'sequence')]` takes the id from a database sequence in `scheduleInsert()` (`Session::persist()`), so the entity has it before the flush, and `BulkOperator::insert()`/`upsert()` give sequence entities without an id theirs; an id set before is kept. `SequenceGenerator` runs the Dialect's query: `SELECT nextval(:sequence)` on PostgreSQL (the name is bound), ``SELECT NEXTVAL(`name`)`` on MariaDB 10.3+; SQLite has no sequences (5342) and MySQL fails the call. The name defaults to `{table}_{column}_seq`, schema-qualified outside `public`. With `allocationSize: n`, one value reserves n ids handed out in order (the pooled optimizer); the sequence must be created with `INCREMENT BY n`, or ids repeat (Doctrine documents the same precondition). Sequences are not transactional: a rolled-back flush leaves a gap.

## 5. Repository

### 5.1 Contract Methods

| Method | Return | Description |
|--------|--------|-------------|
| `find($id)` | `?Entity` | By PK; returns null on miss |
| `get($id)` | `Entity` | Throws `EntityNotFoundException` (`Contract\Exception\NotFound`) — Spec §9.3 |
| `findAll(?Specification)` | `list<Entity>` | With optional filter |
| `findOne(Specification)` | `?Entity` | First match |
| `paginate(?Specification, $limit, ?$cursor)` | `CursorPage` | Keyset pagination |
| `save(Entity)` | `void` | INSERT or UPDATE based on IdentityMap; INSERT for an entity whose row a flush deleted, UPDATE for one that a soft delete marked |
| `remove(Entity)` | `void` | DELETE or soft-delete |
| `count(?Specification)` | `int` | Total matching |

### 5.2 Extended Methods (AbstractRepository)

| Method | Description |
|--------|-------------|
| `withRelations($entities, $names)` | Batch eager-load relations |
| `withTrashed()` | Clone that includes soft-deleted rows |
| `withoutScope($class)` | Clone with a scope suppressed |
| `stream(?Specification)` | Generator yielding untracked entities |
| `findAllAs($dtoClass, ?Specification)` | Hydrate as DTO, not entity |
| `onlyTrashed(?Specification)` | Only soft-deleted rows |

## 6. Connection & Multi-Tenancy

### 6.1 Connection

`Connection` implements `Contract\DatabaseConnection` (ADR-013): nested transactions via savepoints, retry policy with exponential backoff (never inside a transaction), advisory lock delegation, per-query logging. `execute()` returns the number of affected rows.

- The tenant strategy defaults from the PDO driver (pgsql → PostgreSQL, mysql → MySQL, others → Null).
- `acquireAdvisoryLock()` throws `TransactionException` 5234 when the lock is not obtained.
- Advisory locks are transaction-scoped on every database (MySQL locks released at the outermost COMMIT/ROLLBACK).
- `reconnect()` inside a transaction throws 5236 instead of silently discarding it.
- The active tenant (`setTenantId()`, called by `Session::setTenant()`) is re-activated at the start of every outermost transaction, so UnitOfWork writes run under PostgreSQL RLS; `clearTenant()` (via `resetForRequest()`) prevents tenant bleed between requests.
- A transaction owner rolls back only its active boundary. If compensating cleanup fails, `RollbackFailedException` retains the initiating exception as its previous exception and exposes the cleanup error separately.
- A commit that cannot be confirmed raises `CommitFailedException` with `outcomeUnknown` (also available as the previous exception if compensation fails). Quarantine drops the ORM-owned PDO reference and blocks reuse: every later call, `reconnect()` included, raises `ConnectionQuarantinedException` (5282). Discard the session, open a fresh connection and reconcile by the durable operation ID before resubmitting. A caller that owns a separate PDO reference must release it too.
- A rollback or quarantine of a previously flushed write detaches the unit of work and identity map on the built-in connection. Reload entities from a fresh unit of work before retrying; values in objects retained by callers, including generated identities, are not rewound. Event-only flushes preserve the pending events.
- `Session::transactional()` inside a transaction flushes the pending work before its savepoint, so a failure of the nested operation that the caller handles undoes only that operation. When this flush fails, the enclosing `transactional()` cannot commit: it throws the same exception after its operation.
- When the database gives up a transaction (InnoDB on a deadlock, PostgreSQL at any failure, SQLite on `OR ROLLBACK`), no statement is sent in it any more: each fails with SQLSTATE 25P02 and the failure that cost the transaction as its previous exception. `inTransaction()` stays true until its owner rolls back, and `commit()` rolls back and raises `CommitFailedException::byDatabase()`. On PostgreSQL the rollback of a savepoint makes the transaction usable again (ADR-026).
- `afterCommit(\Closure)` runs a callback once the outermost transaction commits (at once outside one); the ROLLBACK of its level (savepoint or transaction) drops it; callbacks run in order, all of them even when one throws, and the first exception is rethrown after the COMMIT.
- Connection errors redact `user`/`password` from the DSN; `ConnectionConfig` marks the password `#[\SensitiveParameter]`.
- Every session runs in UTC (`SET TIME ZONE 'UTC'` on PostgreSQL, `SET time_zone = '+00:00'` on MySQL/MariaDB), so `now()` and `CURRENT_TIMESTAMP` agree with the UTC values the ORM writes.
- `queryLogger:` takes the ORM's `QueryLogger`: `InMemoryQueryLogger` counts statements in tests; `ApplicationLogQueryLogger` writes each one to a PSR-3 logger as a debug record (SQL, duration, binding count, never the values, E-047) and as a warning past `slowQueryMs`. A statement that fails is logged too, once however often it was retried; that it failed is told by its exception. One that an aborted transaction refuses was not sent, and is not logged.

### 6.2 Tenant Strategies

A repository adds `tenant_id = :__tenant_id` to every read of a tenant-scoped entity on every driver, `find()` included, whatever the strategy; without an active tenant the read is refused (`TenancyException`). The strategy adds what the database itself offers:

| Strategy | Default for | Tenant activation | Advisory locks | `tenantWhereFragment()` |
|----------|-------------|-------------------|----------------|-------------------------|
| PostgreSql | pgsql | `set_config('app.current_tenant', …, true)` in each transaction; the row-level security policies read it, a second barrier | `pg_advisory_xact_lock` | null |
| MySql | mysql | None | `GET_LOCK`, released when the outermost transaction ends | `tenant_id = :__tenant_id` |
| Null | other drivers, SQLite included | None | No-op (returns true) | null |

`tenantWhereFragment()` gives the strategy's predicate to SQL that an application writes itself. The repositories do not use it.

### 6.3 Retry Policy

Default: 3 attempts, 50ms base backoff, exponential ×2, max 2000ms. Never retries inside active transactions. After execution starts, a transport failure quarantines the connection and reports SQLSTATE 08007 (transaction resolution unknown), even outside an explicit transaction. On PostgreSQL libpq says whether the connection was lost, not the SQLSTATE or the text of the failure (ADR-027). The ORM does not replay such a statement; a caller may reconcile using its business idempotency key.

## 7. Query System

### 7.1 QueryBuilder

Immutable-result fluent builder. Every method returns a new instance. Resolves PHP property names to DB column names via `ClassMetadata`. All values are PDO-parameterized with auto-suffixed counter names.

### 7.2 SqlFragment

Immutable pair of SQL string + bindings. The universal output of all query construction — guarantees injection-safe SQL by construction.

### 7.3 Specification Composition

```
$spec = (new ActiveStatus())
    ->and(new TenantMatch($tid))
    ->or(new PremiumOverride());

// Compiles to: (status = :status_0) AND (tenant_id = :tenant_id_1) OR (tier = :tier_2)
```

The SQL selects what `isSatisfiedBy()` accepts. A specification with an empty fragment is satisfied by every row: `and()` with it is the other side, `or()` with it is empty too, `not()` of it selects no row.

## 8. Relation Loading

### 8.1 Eager Loading

Single `SELECT WHERE fk IN (...)` per relation. FKs are collected from all parent entities, one query issued, results distributed back. Zero N+1. `Session::loadRelations()` and `AbstractRepository::withRelations()` load named relations on request; `#[Relation(fetch: RelationLoadMode::EAGER)]` (or `'eager'`) loads the relation with every entity a repository or the loader hydrates, its targets' eager relations included, before their postLoad.

### 8.2 Lazy Loading

`fetch: RelationLoadMode::LAZY`, the default, wires every hydrated entity's relations for first use:

- a `belongs_to` whose foreign key is set and points at the target's id gets a PHP 8.4 lazy ghost (`ReflectionClass::newLazyGhost()`), stored in the IdentityMap at once so every reference to the row shares it; the first property access selects the row, or throws `EntityNotFoundException` when it is gone; a repository read or an eager load of the row fills the ghost without its query; a target class with subclasses in a single-table hierarchy loads eagerly instead (§3.4);
- a `has_many` or `many_to_many` whose property type accepts it (iterable, Countable, Traversable, untyped) gets a `LazyCollection`, which selects on first iteration, `count()`, offset or `toList()`; an `array` property is loaded only on request;
- a `has_one` is loaded on request or eagerly.

### 8.3 Supported Relation Types

| Type | Strategy |
|------|----------|
| `has_one` | FK on target, single entity result |
| `has_many` | FK on target, list result |
| `belongs_to` | FK on parent, single entity result |
| `many_to_many` | Pivot table JOIN, list result (read only: pivot rows are not written) |

`polymorphic: true` with `morphType` (the type column): a `belongs_to` loads the class its row's type names, one query per type; a `has_one` or `has_many` selects the children whose type is the parent's alias, or `morphClass`. The aliases come from the `MorphMap` that `MetadataRegistry` carries (the class name when unmapped); an unknown stored type is 5348.

### 8.4 Cascade and Foreign Keys

`cascade: ['persist']` makes `persist()` reach the related entities held in memory, at `scheduleInsert()` and again at each flush (persistence by reachability: a new child added to a loaded collection is inserted). `cascade: ['remove']` makes `remove()` and `forceDelete()` reach them, loading a lazy relation first, and schedules them before the entity, so they are deleted first. Foreign keys follow the references: a child reached through a cascading `has_many`/`has_one` takes its parent's id (and type, when polymorphic), and an entity takes the id (and type) of the entity its `belongs_to` holds, at insert or before the dirty check of a managed entity. A `belongs_to` gives the column that its `ownerKey` names. The inserts run parents and referenced entities first, and a circle among inserts, or among removals, is 5352; the updates run in the same order, and may refer to each other, since their rows exist. `fetch` other than eager/lazy, `cascade` other than persist/remove, and `polymorphic` without `morphType` are 5346.

A flush is refused (5347), as Doctrine refuses it, when a relation that does not cascade persist holds an entity that has no row, and that neither `persist()` nor another cascade reaches. Such an entity is a new one, also when its generated id holds a default such as `0`, or one whose row a flush deleted and that the relation would bring back if it cascaded (§8.5). An entity with another id may stand for a row that was not read, and is accepted. So is one that the same flush deletes: its key is written, and the database decides.

A removal reaches the children that are still the entity's: those without a row, unless their `belongs_to` names another parent, those whose key names its row, and those that its collection, when it cascades persist, gained since the last flush. A child that went to another parent stays, although the collection that it left still holds it. A removal neither reaches an entity whose row is gone nor anything through it (§8.5). `remove()` decides this when it is called, so it does not know a move that only the collection of the other parent shows and that no flush has written yet. The cascade of a soft delete (ADR-010) follows the same rule as it runs, in the flush.

In a managed entity the side that changed since the last flush gives the key. When several did, the first of these does:

1. a `belongs_to` that holds another entity;
2. a parent whose cascading collection gained the entity, the last one of several;
3. the property of the key, changed by the application;
4. a `belongs_to` set to null, which clears the key (and type);
5. a parent whose collection still holds the entity, when the parent that had the key, and held it as well at the last flush, let it go.

A side that was only read changes nothing, nor does a collection that gains an entity whose key names its parent already, by the row that the parent has or had before its removal (§8.5). Neither does a collection that goes on holding the entity after its key went elsewhere: that parent gives its key again only once a flush has seen its collection without the entity, or by rule 5. An application therefore takes a child out of the collection that it leaves. A new entity takes its key from the parent whose collection holds it at the flush, not from one that held it at `persist()` and let it go. A parent on its way out gives its key as well, when no other side does: one that is only marked as deleted keeps its row, so its key is as good as before. One whose row the flush deletes gives it only to a new entity that was persisted through it since the last flush, and the database decides what becomes of that. A parent that the flush inserts gives its key in that flush: the child counts as dirty, and its UPDATE runs after the INSERT. An equal key is not written, so it may be `readonly`, and a ghost gives its id without being read. One that another session made is read for it, and no cascade inserts it; one from before `resetForRequest()` or a failed flush is refused (5273). A readonly key takes the first value only. When a relation names another row, be it a reference that changed, a collection that gained the entity or a second relation over the same key, the flush is refused (5211).

An entity that another session read has its row, so a relation that cascades persist inserts no copy of it. This is known by the id that the database generates: when it is no default, one SELECT asks whether the row is there. If it is not, the entity is new and is inserted. A `belongs_to` takes the id, and the entity stays with the session that read it. A parent whose `has_many` or `has_one` holds it writes its key to that row, so this session manages it from then on; what had changed in it before is for the other session to write. Where the application gives the ids, or a sequence does, such an entity is inserted, and the database refuses the id that is taken. So does `persist()` of the entity itself insert it, which asks for a row. Call `find()` in the session that writes.

### 8.5 Removed Entities

A relation that goes on holding an entity whose removal was flushed asks for no insert of it, whether it cascades or not; neither does `persist()` or `save()` of its holder. The entity gets a row again

- by `persist()` or `save()` of itself;
- when a relation that cascades persist gains it after that flush, which one that let it go and holds it again does if a flush came in between;
- by `persist()` of a holder that has no row itself, which is inserted with all that it holds.

It is a new row: `#[Version]` starts at 0, the mark of a soft delete is gone, and an id that the database generates is generated again. A readonly property cannot take that, so `persist()` of such an entity is refused (5211): persist a new instance.

The removal of an entity without a row sends nothing, because the row that has its id by now, if any, is another's. So it is for one that an earlier flush deleted, and for a new one, whether it was persisted or only held by a parent that is removed. What such an entity holds is left alone too: its own children went with its row, and another's are not its to remove.

The cascade of a removal leaves an entity that a soft delete marked before as it is, with what it holds: it keeps the moment of its own deletion and its version, and its callbacks do not run again. `remove()` of the entity itself marks it once more, `forceDelete()` of its parent deletes its row, and a `restore()` that is not flushed is taken back.

**A limit.** A new entity that nobody persisted, with a `#[Version]` and an id that the application gives, looks the same as one whose row another writer has deleted. When the removal of a parent reaches it, no row has its id, and the flush fails with `OptimisticLockException`. To take it for a new one would hide the real conflict. Take it out of the parent before the removal.

An entity that a soft delete marked has its row still, so nothing inserts it. The same calls and relations manage it again, and so does a query or a relation that reads it. What changed since the removal is then an UPDATE of that row, and the entity stays deleted. `restore()` takes the mark off as well; what changed meanwhile is written, and the children gained meanwhile are inserted, in the same flush. For an entity whose row the session never read, `persist()` writes every column and `restore()` only the mark. `restore()` is refused (5241) for one whose row a flush deleted.

What referred to the entity follows it to the new row:

- A key that was set while the entity had its old row takes the new id, through the `belongs_to` or the parent that has not changed. A key that was set before or after that time names another row with the same id, and stays.
- Coming back is no gain. A parent that held the child already when one of the two was removed gives it no key but that one, or the first for a child without a key. A child that went to another parent meanwhile stays there.
- When the new row has the number of the old one, the key is written again, because `ON DELETE SET NULL` may have cleared it. The row counts one more version then. A polymorphic key, which no foreign key constrains, is left alone.
- No key takes the id of an entity without a row. Another side may give the key meanwhile, and the reference stays a change until its entity has a row.

An id that the database generates is none before the INSERT, whatever the property holds until then. `0` and an empty string are defaults, unless the session read the entity with that id. An entity that a listener or a callback persists while a flush runs is inserted by the next one, and gives no key until then. A database can give an id again, as SQLite does without `AUTOINCREMENT` after the row with the highest one is deleted. Writing the number that the key already has is no change then, and the key follows its reference: to name the other row, set the reference.

## 9. Pagination

### 9.1 CursorPage

Single-column cursor (primary key). Over-fetch `LIMIT + 1` pattern. Base64url-encoded JSON cursor.

### 9.2 CompositeCursorPage

Multi-column cursor for arbitrary ORDER BY. Portable WHERE expansion (no row-value syntax). `buildWhereFragment()` returns the predicate for the caller's query; `decodeCursor()` refuses (5230) a cursor that is not a map of columns, an empty map included. `buildWhereFragment()` refuses (5230) an ORDER BY column without a value or with a list or a map as its value, and ignores the other values. SQLite compares dates as text, so there a date column must hold them as the ORM writes them (`Y-m-d H:i:s.u`, in UTC).

### 9.3 Cursor Trust Model

Cursors are client-controlled. Cursor columns always come from the server — the primary key in `AbstractRepository::paginate()`, `$cursorColumns` or the ORDER BY in `ReadModelQuery::cursorPaginate()`. Only values are read from the cursor, always bound. The WHERE compares columns of the tables, so a cursor is refused (5223) when an expression, or the alias that `select()` gives to one, comes before a column in the ORDER BY; after the columns it changes no page, because they are unique. A cursor that is malformed or has no plain value for one of these columns raises `InvalidCursorException` 5230. A plain value that does not fit the type of the column reaches the database: PostgreSQL refuses it, and the call fails with `QueryException` 5221. `ReadModelQuery` groups user conditions before appending the cursor predicate so `orWhere()` cannot bypass it. The keyset predicate is the portable expansion `(c1 ⋚ :a) OR (c1 = :b AND c2 ⋚ :c)…` with `>` for ASC and `<` for DESC, and a distinct placeholder per occurrence (MySQL native prepares reject repeated names).

## 10. Schema & Migration

### 10.1 SchemaComparator

Reads the live table through the Dialect's catalog queries: `information_schema` on PostgreSQL and MySQL (where the mapping's `public` schema means the current database), `pragma_table_info` and `pragma_index_list` on SQLite. Computes the `TableDiff` between the mapping and the live table, with the Dialect mapping TypeRegistry keys to column types: missing columns are added, types that differ are modified, live columns the mapping lacks are left alone. The mapped columns include the embedded ones, the soft-delete and the version column. Each `#[Index]` the table lacks by name is created; live indexes the mapping lacks are left alone. A single-table hierarchy is compared once, through its root (§3.4). A new table carries its primary key, its identity column (identity strategy) and its id sequence with the allocation size as increment (sequence strategy). Emits RLS policies for new `rlsEnabled` tables on PostgreSQL.

### 10.2 EntityGenerator

Reverse-maps a live DB table to a PHP entity stub through the same catalog queries, on PostgreSQL, MySQL and SQLite. Auto-detects: PK strategy (identity when the database generates the value: serial or identity column, AUTO_INCREMENT, SQLite's INTEGER PRIMARY KEY), soft-delete columns (nullable, of a date or text type), version columns (integers), row security (`pg_class.relrowsecurity`, PostgreSQL). Every property names its column and its TypeRegistry key; a decimal is a string, and so is a type without a converter. The names come from the database, so they are escaped as PHP strings and reduced to PHP identifiers for the class, the file and the properties. A catalog query that fails is reported (5221), because a stub without `rlsEnabled` would read without a tenant; so is a file that cannot be written (5355).

### 10.3 MigrationExecutor

`migrate()` applies the pending `Migration` objects in version order, and `rollback()` reverts the one that was applied last, each in a transaction; `_orm_migrations` has the versions that are applied. A migration may arrive late, with a version below others that are applied, as when a branch is merged: it is applied too, and it is the first that `rollback()` reverts, because the others ran without it. The order is that of `applied_at`, the clock of the database server, and within one instant that of the versions; on SQLite, whose `applied_at` has whole seconds, it is that of the `rowid`. The history knows a migration by its version alone, so two that share one are refused (5297) by every method, before the lock and before any `up()` or `down()`. `dryRun()` and `migrate:status` only read; `pending()` creates a missing `_orm_migrations`. `migrate()` and `rollback()` hold a session-scoped lock for the whole run: `pg_try_advisory_lock(MigrationExecutor::LOCK_KEY)` polled every 100 ms on PostgreSQL, `GET_LOCK(MigrationExecutor::LOCK_NAME, timeout)` on MySQL/MariaDB, none on SQLite (one writer per file). A second migrator waits up to `lockTimeoutSeconds` (60 by default) and then throws 5291. `MigrationGenerator` writes classes typed against `DatabaseConnection`, in its Dialect's DDL (PostgreSQL by default): the id sequence before a new table, the identity column (`GENERATED BY DEFAULT AS IDENTITY`, `AUTO_INCREMENT`, `INTEGER PRIMARY KEY AUTOINCREMENT`) and the `PRIMARY KEY`, `ALTER COLUMN … TYPE` or `MODIFY COLUMN` (a TODO comment on SQLite, which cannot change a type in place), and in down() the matching `DROP INDEX`, `DROP COLUMN` and `DROP SEQUENCE`; versioned `Ymd_His_u` in UTC (microseconds keep two generations of one second apart), and never overwrites an existing file (5297); a file that cannot be written is 5299; the audit tables it creates are `AuditableBehavior`'s, in the same Dialect.

## 11. Caching

### 11.1 Entity Cache

`EntityCache` stores rows (column => database value), never instances, as Doctrine's second-level cache does. `NullCache` is the default; `SecondLevelCache` is in-process, partitioned by region, with a TTL per row (`#[Cacheable(ttl)]`, else the `CacheRegion`'s, 300 s when not configured; 0 never expires) and `CacheRegion::$maxItems` evicting the least recently used row. The same instance goes to the `UnitOfWork` (`cache:`), the `RepositoryFactory` (`cache:`) and `BulkOperator::withCache()`:

- `AbstractRepository::find()` reads through it after an IdentityMap miss; a hit is hydrated like a database row (a new managed instance with its snapshot and postLoad); a miss stores the row as read. `withTrashed()` neither reads nor fills it.
- Inside a transaction `find()` neither reads nor fills it: a row read there can be rolled back, and the cached one is older than what the transaction changed, as the eviction waits for the commit.
- The unit of work evicts the rows of updated, removed, restored and force-deleted entities, and of the children that a soft delete reached, after the outermost commit, each under the id that it had when it was written; a rollback evicts nothing; an insert stores nothing.
- `BulkOperator` evicts the whole class after `update()`, `delete()` and `upsert()` commit.
- A composite id is keyed by column in sorted order with string values, so lookups and evictions agree whatever the order or type of the values.
- A class of a single-table hierarchy is keyed by its root, like the IdentityMap (§3.4): a hit of another class is hydrated and tracked, and `find()` returns null for it.
- A tenant-scoped entity cannot be cacheable (5344): its rows depend on the tenant. Other processes' writes do not reach an in-process cache: the TTL bounds staleness in a cluster.
- `SharedEntityCache` keeps the same rows on a PSR-16 backend that processes share (ADR-020): keys hashed into PSR-16's portable form, a version token per class and per region in every key, so `invalidateClass()` and `invalidateRegion()` write a new token instead of deleting a group of keys, which PSR-16 cannot do; a token the backend lost is replaced, never read as an old one. A TTL of 0 passes PSR-16's null TTL; `maxItems` is the backend's eviction.

### 11.2 Query Cache

`QueryCache` interface for `ReadModelQuery` result caching. Implementations: `ArrayQueryCache` (per-request), `NullQueryCache` (no-op), `SharedQueryCache` (a PSR-16 backend; `clear()` writes a new namespace token instead of clearing a shared backend). A cache key is the tag and the SHA-256 of SQL + bindings; it holds no tenant. Inside a transaction `withCache()` neither reads nor fills the cache: the rows there can be those of the tenant that row-level security applies, or uncommitted.

## 12. Bulk Operations

`BulkOperator` provides: `insert()` (multi-row INSERT), `update()` (CASE WHEN pattern), `delete()` (WHERE IN), `upsert()` (ON CONFLICT DO UPDATE). All run in configurable chunk sizes inside transactions; INSERT and upsert write the embedded columns too, and the discriminator value of a single-table hierarchy's class (§3.4). Bypasses UoW and IdentityMap — designed for import/migration scenarios.

## 13. Error Code Map

Block **5200–5399**, prefix **ORM**, in the registry of kariricode/exception (CODE-BLOCKS.md). Generated from `src/Exception`: every exception implements `OrmException` and extends the kariricode/exception base of exactly one `kariricode/contract` family (ADR-019); each class fixes its own `OrmCode` case in its private constructor (ADR-022), `getCode()` returns the value and the message opens with `[ORM_value]`. The classes of a block implement its interface (`MappingException`, `QueryDefinitionException`, …), one `catch` for the block. Messages never echo input values (E-047); identifiers a request can supply are quoted and cut at 128 characters.

| Code | `OrmCode` case | Exception | Block | Named constructors | Family |
|------|----------------|-----------|-------|--------------------|--------|
| 5201 | `MissingEntityAttribute` | MissingEntityAttributeException | MappingException | `on` | Configuration |
| 5202 | `MissingIdProperty` | MissingIdPropertyException | MappingException | `on` | Configuration |
| 5203 | `AmbiguousId` | AmbiguousIdException | MappingException | `on` | Configuration |
| 5204 | `TableNotIntrospectable` | TableNotIntrospectableException | MappingException | `named` | Configuration |
| 5205 | `CircularEmbedded` | CircularEmbeddedException | MappingException | `in` | Configuration |
| 5206 | `InvalidDiscriminatorMap` | InvalidDiscriminatorMapException | MappingException | `atKey` | Configuration |
| 5207 | `UnknownRelation` | UnknownRelationException | MappingException | `named` | Configuration |
| 5208 | `UnsupportedRelationType` | UnsupportedRelationTypeException | MappingException | `named` | Configuration |
| 5209 | `SoftDeleteColumnNotMapped` | SoftDeleteColumnNotMappedException | MappingException | `on` | Configuration |
| 5210 | `NotAnEntity` | NotAnEntityException | MappingException | `on` | Configuration |
| 5211 | `PropertyNotWritable` | PropertyNotWritableException | HydrationException | `during`, `withGeneratedId`, `withForeignKey` | Runtime |
| 5212 | `TypeConversionFailed` | TypeConversionFailedException | HydrationException | `storedValue` | Runtime |
| 5213 | `UnknownType` | UnknownTypeException | HydrationException | `named` | Runtime |
| 5214 | `UnknownEnumCase` | UnknownEnumCaseException | HydrationException | `of` | Runtime |
| 5215 | `ValueNotConvertible` | ValueNotConvertibleException | HydrationException | `byType` | Runtime |
| 5221 | `QueryExecutionFailed` | QueryException | — | `executionFailed`, `inAbortedTransaction` | Runtime |
| 5222 | `InvalidOrderDirection` | InvalidOrderDirectionException | QueryDefinitionException | `given` | Validation |
| 5223 | `CursorRequiresOrderBy` | CursorRequiresOrderByException | QueryDefinitionException | `missing`, `expressionFirst` | Validation |
| 5224 | `BulkInsertNoColumns` | BulkInsertNoColumnsException | QueryDefinitionException | `forEntity` | Validation |
| 5225 | `UnknownProperty` | UnknownPropertyException | QueryDefinitionException | `named` | Validation |
| 5226 | `UpsertNoConflictColumns` | UpsertNoConflictColumnsException | QueryDefinitionException | `forEntity` | Validation |
| 5227 | `InvalidIdentifier` | InvalidIdentifierException | QueryDefinitionException | `given` | Validation |
| 5228 | `CompositeKeyNotSupported` | CompositeKeyNotSupportedException | QueryDefinitionException | `inOperation` | Validation |
| 5229 | `InvalidCompositeId` | InvalidCompositeIdException | QueryDefinitionException | `forEntity` | Validation |
| 5230 | `MalformedCursor` | InvalidCursorException | — | `malformed` | Protocol |
| 5231 | `CommitFailed` | CommitFailedException | TransactionException | `byDatabase`, `outcomeUnknown` | Runtime |
| 5232 | `RollbackFailed` | RollbackFailedException | TransactionException | `byDatabase`, `afterFailure` | Runtime |
| 5233 | `NoActiveTransaction` | NoActiveTransactionException | TransactionException | `toEnd`, `requiredForOutbox` | Runtime |
| 5234 | `AdvisoryLockNotAcquired` | AdvisoryLockNotAcquiredException | TransactionException | `heldElsewhere` | Runtime |
| 5235 | `VersionMismatch` | OptimisticLockException | — | `versionMismatch` | Conflict (under Runtime; ADR-021) |
| 5236 | `ReconnectInsideTransaction` | ReconnectInsideTransactionException | TransactionException | `wouldDiscard` | Runtime |
| 5237 | `UnsupportedLock` | UnsupportedLockException | TransactionException | `onDriver` | Runtime |
| 5238 | `RetryNotAllowed` | RetryNotAllowedException | TransactionException | `insideWork`, `attemptsOutOfRange` | Runtime |
| 5239 | `OutboxRowChanged` | OutboxRowChangedException | TransactionException | `underLock` | Runtime |
| 5240 | `OutboxEventConflict` | OutboxEventConflictException | — | `identityMismatch` | Conflict |
| 5241 | `EntityNotFoundById` | EntityNotFoundByIdException | EntityNotFoundException | `forId` | NotFound |
| 5242 | `EntityNotFoundBySpecification` | EntityNotFoundBySpecificationException | EntityNotFoundException | `matching` | NotFound |
| 5251 | `EntityAlreadyDeleted` | EntityAlreadyDeletedException | SoftDeleteException | `of` | Configuration |
| 5252 | `SoftDeleteColumnUnmapped` | SoftDeleteColumnUnmappedException | SoftDeleteException | `on` | Configuration |
| 5253 | `EntityNotSoftDeletable` | EntityNotSoftDeletableException | SoftDeleteException | `on` | Configuration |
| 5261 | `ReadOnlyMutation` | ReadOnlyException | — | `mutationNotAllowed` | Runtime |
| 5271 | `MissingTenantContext` | MissingTenantContextException | TenancyException | `beforeRls` | Runtime |
| 5272 | `RlsActivationFailed` | RlsActivationFailedException | TenancyException | `forTenant` | Runtime |
| 5273 | `TenantBoundary` | TenantBoundaryException | TenancyException | one per `TenantBreach` case | Runtime |
| 5281 | `ConnectionFailed` | ConnectionException | — | `connectionFailed`, `invalidNativeHandle` | Runtime |
| 5282 | `ConnectionQuarantined` | ConnectionQuarantinedException | — | `afterUnconfirmedResult` | Runtime |
| 5291 | `MigrationLockNotAcquired` | MigrationLockNotAcquiredException | MigrationException | `heldBy` | Runtime |
| 5292 | `MigrationExecutionFailed` | MigrationExecutionFailedException | MigrationException | `atVersion` | Runtime |
| 5293 | `MigrationApplyFailed` | MigrationApplyFailedException | MigrationException | `atVersion` | Runtime |
| 5294 | `MigrationRevertFailed` | MigrationRevertFailedException | MigrationException | `atVersion` | Runtime |
| 5295 | `MigrationNotFound` | MigrationNotFoundException | MigrationException | `forVersion` | Runtime |
| 5296 | `NothingToGenerate` | NothingToGenerateException | MigrationException | `noDifferences` | Runtime |
| 5297 | `MigrationVersionTaken` | MigrationVersionTakenException | MigrationException | `forVersion`, `sharedBy` | Runtime |
| 5298 | `MigrationInTransaction` | MigrationInTransactionException | MigrationException | `onMySql` | Runtime |
| 5299 | `MigrationFileNotWritten` | MigrationFileNotWrittenException | MigrationException | `inDirectory` | Runtime |
| 5301 | `UnsupportedSpecificationField` | UnsupportedSpecificationFieldException | SpecificationException | `named` | Validation |
| 5302 | `InvalidSpecificationValue` | InvalidSpecificationValueException | SpecificationException | `forField` | Validation |
| 5311 | `EntityClassNotFound` | EntityClassNotFoundException | RepositoryException | `named` | Configuration |
| 5312 | `InvalidRepositoryClass` | InvalidRepositoryClassException | RepositoryException | `named` | Configuration |
| 5321 | `PostFlushListenerFailed` | FlushListenerException | — | `postFlushFailed` | Runtime |
| 5322 | `BatchInsertMismatch` | BatchInsertMismatchException | — | `rowsMissing` | Runtime |
| 5331 | `InvalidChunkSize` | InvalidChunkSizeException | QueryDefinitionException | `belowOne`, `sizeBelowOne`, `limitBelowOne` | Validation |
| 5332 | `UnsafeQuery` | UnsafeQueryException | QueryDefinitionException | one per `UnsafeQueryRule` case | Runtime |
| 5333 | `InvalidRelayAttempts` | InvalidRelayAttemptsException | QueryDefinitionException | `outOfRange` | Validation |
| 5341 | `UnknownIdStrategy` | UnknownIdStrategyException | MappingException | `on` | Configuration |
| 5342 | `SequenceNotSupported` | SequenceNotSupportedException | MappingException | `byDriver` | Configuration |
| 5343 | `InvalidAllocationSize` | InvalidAllocationSizeException | MappingException | `on` | Configuration |
| 5344 | `CacheableTenantScoped` | CacheableTenantScopedException | MappingException | `on` | Configuration |
| 5345 | `UnknownIndexColumn` | UnknownIndexColumnException | MappingException | `named` | Configuration |
| 5346 | `InvalidRelationOption` | InvalidRelationOptionException | MappingException | `on` | Configuration |
| 5347 | `NewEntityNotPersisted` | NewEntityNotPersistedException | MappingException | `at` | Configuration |
| 5348 | `UnknownMorphType` | UnknownMorphTypeException | MappingException | `inRelation` | Configuration |
| 5349 | `UnknownDiscriminatorValue` | UnknownDiscriminatorValueException | MappingException | `inColumn` | Configuration |
| 5350 | `InheritedPrivateProperty` | InheritedPrivatePropertyException | MappingException | `named` | Configuration |
| 5351 | `RootOnlyAttribute` | RootOnlyAttributeException | MappingException | `declaredBy` | Configuration |
| 5352 | `CyclicDependency` | CyclicDependencyException | MappingException | `detected` | Runtime |
| 5353 | `MissingCompiledMapping` | MissingCompiledMappingException | MappingException | `onLookup` | Runtime |
| 5354 | `UnsafeConstructorMapping` | UnsafeConstructorMappingException | MappingException | `unsupported` | Runtime |
| 5355 | `EntityFileNotWritten` | EntityFileNotWrittenException | MappingException | `inDirectory` | Configuration |
| 5361 | `InvalidBinding` | ServiceBindingException | — | `invalidBinding` | ContainerFailure |

## 14. Type Converter Registry

| Key(s) | Converter | PHP → DB |
|--------|-----------|----------|
| string, text, varchar, char | StringConverter | `(string)` |
| int, integer, bigint, smallint | IntConverter | `(int)` |
| float, double | FloatConverter | `(float)` |
| decimal, numeric, money | DecimalConverter | `(string)` — preserves precision; SQLite stores a float, of which 15 digits are read, without an exponent |
| bool, boolean | BoolConverter | `(bool)` — handles PG `t`/`f` |
| uuid | UuidConverter | `(string)` |
| datetime, datetime_immutable, timestamp(tz) | DateTimeImmutableConverter | UTC `Y-m-d H:i:s.u`; stored values without an offset are read as UTC |
| json, jsonb, array | JsonConverter | `json_encode` / `json_decode` |
| `{FQCN}` (enum) | EnumConverter | Case name (pure) or `->value` (backed) |

## 15. File Inventory

Counted for 8.4.0. Every file holds one type: 231 are tagged `@api` and 15 `@internal`.

| Path | Files |
|------|-------|
| src/Attribute | 20 |
| src/Core/Behavior | 8 |
| src/Core/Bulk | 1 |
| src/Core/Cache | 8 |
| src/Core/Clock | 1 |
| src/Core/Connection | 9 |
| src/Contract | 18 |
| src/Session.php | 1 |
| src/Event | 1 |
| src/Exception | 92 |
| src/Core/Flush | 1 |
| src/Core/Hydration | 13 |
| src/Core/Identity | 1 |
| src/Core/Logging | 3 |
| src/Core/Mapping | 11 |
| src/Core/Migration | 5 |
| src/Core/Outbox | 4 |
| src/Core/Pagination | 2 |
| src/Provider | 2 |
| src/Core/Query | 5 |
| src/Core/ReadModel | 3 |
| src/Core/Relation | 4 |
| src/Core/Repository | 3 |
| src/Core/Schema | 9 |
| src/Core/Specification | 5 |
| src/Core/Tenancy | 4 |
| src/Core/UnitOfWork | 8 |
| src/Integration/Console | 4 |
| **Total** | **246** |

## 16. Performance Characteristics

| Operation | Complexity | Notes |
|-----------|-----------|-------|
| Metadata lookup | O(1) | Cached in MetadataRegistry |
| Identity map hit | O(1) | Hash-map keyed by class + serialized ID |
| Dirty detection | O(columns) | Per-entity, in-memory only |
| Cursor pagination | O(1) relative to page depth | Keyset, no OFFSET scan |
| Batch relation load | O(1) queries per relation | IN (...) batching |
| Bulk INSERT | O(n/chunk) statements | Multi-row VALUES |

## 17. ARFA 1.3 Conformance

**Level:** 1 (Core), that of the runtime the ORM's own code needs: any PHP 8.4, one request at a time (Spec V4.11.0 §4). This section is about the package. It is no evidence for the application around it, whose part §17.2 lists.

### 17.1 Principles

| Principle | Claim | What it covers, and where it ends | Evidence |
|-----------|-------|-----------------------------------|----------|
| P1 — Immutable State Transformation | For values | The mapping metadata, `SqlFragment`, `CursorPage`, `ChangeSet` and the snapshots of the unit of work never change once built. A snapshot holds the scalars that `TypeConverter::toDb()` gives, so an edit of the entity, or of a date, a list or an embedded object inside it, leaves the snapshot as it was and counts as a change (§4.2). Entities are identities, not values. The application changes their properties, foreign keys included (§8.4), and the unit of work their generated id, version, keys and timestamps | `SnapshotComparerTest`, `ArfaConformanceTest::aConverterGivesTheDatabaseAScalar` |
| P2 — Reactive Flow Composition | Synchronous | `flush()` composes fixed steps (§4.1): until the commit, the first that fails stops the others, and the transaction rolls back. Level 1 asks for synchronous composition; nothing here is asynchronous | `FlushLifecycleTest` |
| P3 — Metric-Driven Adaptive Control | Not claimed | Recommended at level 1. `RetryPolicy` (§6.3) decides from the kind of a failure and the number of attempts; it reads no metrics and changes no configuration | — |
| P4 — Protocol Independence | Full | The source names no transport type and reads no superglobal or standard stream. The four migration commands are an adapter for kariricode/console, and `MigrationExecutor` gives the same result, database and refusals without them. The Dialects are independence of the database, which is not P4 | `ArfaConformanceTest::onlyTheConsoleCommandsKnowATransport`, `MigrationCommandsTest::theExecutorDoesTheSameWithoutAConsole` |
| P5 — Continuous Observability | Log and metrics | Each statement that is sent goes to the connection's one `QueryLogger`, also one that fails: as a PSR-3 record without its values, or as a duration for the application's exporter, which also gets those of `flush()`, the identity map and the entity cache. That a statement failed is told by its exception. The ORM opens no span, carries no trace id and profiles nothing; the application can build spans from the durations | `ApplicationLogQueryLoggerTest`, `OrmServiceProviderTest`, `BulkOperatorSqliteTest` |

### 17.2 What level 1 asks of the application

ARFA 1.3 §6.2 describes a runtime, of which the ORM is one component. What the last column leaves to the application is **not verified here**.

| ARFA 1.3 §6.2 | | In this package |
|---------------|---|-----------------|
| `PayloadState` with the invariants I1 to I4 | required | None, so the application has to show them. An entity is no `PayloadState`: it changes in place (I1), its `#[Version]` counts the writes of a row and starts again with a new one (I2), and it has neither a transition history (I3) nor a hash of its data (I4) |
| Synchronous `ProcessorPipeline` | required | None: `flush()` is a fixed sequence. kariricode/processor-pipeline is the ecosystem's |
| DPO | required | None: the ORM gets prepared data. It checks types and the mapping, not the input of a request |
| Protocol abstraction for request and response | required | P4 above, for the operations that the ORM has |
| Adaptive control with metrics per request | recommended | None (P3) |
| Observability with synchronous export | recommended | P5 above. The exporter of `OrmTelemetry` runs in the call that it measures, and a failure of it fails no write |
| State history with a retention policy | recommended | None. `#[Auditable]` adds a row for each update in the same transaction, and nothing removes them |

### 17.3 What the source tree shows

`tests/Conformance/ArfaConformanceTest` checks P1 and P4 as above and these rules of Spec V4.11.0: final classes (§5.4), the values of enums (§10), no static state (§12), names (§16), the docblocks (§17), accessors (§18), magic methods and the depth of inheritance (§29.2), the declared levels (§29.3), named arguments (§30), no duck typing (§31), the committed configuration and toolchain (§31, §32), with the errata E-001 to E-005, E-009 and E-044. `ExceptionConformanceTest` checks §8.4: each exception on the kariricode/exception base of its family, each factory with its own `OrmCode` case. `CodeBlockRegistryTest` compares `OrmCode` with `ErrorCodeTable` and the registry of kariricode/exception, and `SectionMarkerTest` the section markers.

## 18. Ecosystem Dependencies

From `composer.json`:

```text
kariricode/orm
├── requires
│   ├── php ^8.4 and ext-pdo, with the PDO driver of the database
│   ├── kariricode/contract ^2.14.1       → interfaces and enums
│   ├── kariricode/console ^7.1           → migration commands (ADR-023)
│   ├── kariricode/exception ^3.0         → family bases of OrmCode (ADR-019)
│   └── psr/clock ^1.0, psr/log ^3.0, psr/simple-cache ^3.0 → interfaces (ADR-020)
└── suggests
    ├── kariricode/cache              → SecondLevelCache backend
    ├── kariricode/dataflow           → outbox relay pipeline
    ├── kariricode/event-dispatcher   → domain event relay
    ├── kariricode/logging            → QueryLogger implementation
    └── kariricode/processor-pipeline → pipelines before and after a flush
```

## 19. Test Matrix

| Suite | SQLite | PostgreSQL | MySQL/MariaDB |
|-------|--------|------------|---------------|
| Unit | ✓ | — | — |
| Persistence lifecycle (identity, tracking, dirty-only, soft-delete, optimistic lock, cursor forgery) | ✓ | ✓ | ✓ |
| Read-model cursors (composite DESC with ties) | ✓ | ✓ | ✓ |
| Row-level security (generated DDL, non-owner role) | — | ✓ | — |
| WHERE-based tenancy (find by id, global entities, fail closed) | ✓ (MySQL strategy) | — | ✓ |
| Advisory locks (two sessions) | — | ✓ | ✓ |
| UTC session time zone and datetime round trip | — | ✓ | ✓ |
| Migration lock (two migrators) | — | ✓ | ✓ |
| Order of a rollback (every order of arrival of four migrations) | ✓ | ✓ | ✓ |
| Sequence ids (allocation size) | ✓ (refused, 5342) | ✓ | ✓ (MariaDB) |
| Schema round trip (catalog, DDL, primary key, indexes, embedded columns) | ✓ | ✓ | ✓ |
| Single Table Inheritance round trip (one table, kinds written and selected) | ✓ | ✓ | ✓ |
| Removed and soft-deleted entities: what inserts them, the keys that follow them, the children that a removal reaches | ✓ | — | — |
| Relations (fetch modes, cascade, polymorphic), Single Table Inheritance read paths, second-level cache, post-load, after-commit hooks | ✓ | — | — |

PostgreSQL and MySQL suites run when `ORM_TEST_PGSQL_DSN` / `ORM_TEST_MYSQL_DSN` (plus user/password variables) are set and are skipped otherwise. In CI the `databases` job runs the integration suite on PostgreSQL 16, MariaDB 10.11 and MySQL 8.4 with `--fail-on-skipped`.

---

*KaririCode\\ORM 8.3.0 — ARFA 1.3 L1 · Spec V4.11.0*
*© 2025-2026 Walmir Silva. MIT License. Patent Pending.*
