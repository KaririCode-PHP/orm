# ADR-018: Every mapping option is applied (Q20)

**Status:** Accepted
**Date:** 2026-12-06
**Authors:** Walmir Silva

## Context

QD-V433-COMPLIANCE §5 items 7 to 11 list what 4.8.1 read from the mapping but never applied, and where the ORM's behaviour depended on the application's discipline: `#[Relation]` `fetch`, `cascade` and the polymorphic options, `#[PostLoad]` and `Behavior::onPostLoad()`, `#[Discriminator]`, `#[Index]`, `#[Id(strategy: 'sequence')]`, `#[Cacheable(ttl)]` and `CacheRegion::$maxItems`; a second-level cache nothing read or invalidated; schema tooling that read `information_schema` on every database; `DomainEventPublisher::flushAndPublish()` publishing nothing; datetimes written as wall-clock time; migration versions that collide within a second and no migration lock.

Each option could be applied or removed in the next major. No package depends on the ORM and it has no installable release, so either is possible. Removing them would leave the ORM below the data mappers it is measured against; the decision is to apply every one, following Doctrine ORM 3.7 where it has settled the question, and the database manuals for what each database guarantees. The breaking changes ship as 5.0.0.

## Decision

### Datetimes are UTC

`DateTimeImmutableConverter::toDb()` converts the instant to UTC before formatting it; `toPHP()` reads text without an offset as UTC and converts text with one. `Connection` sets the session time zone to UTC on PostgreSQL and MySQL/MariaDB, so `NOW()` and `CURRENT_TIMESTAMP` defaults agree with what the ORM writes; the behaviours and the soft delete stamp the current instant in UTC; MySQL datetime columns are `DATETIME(6)`.

PostgreSQL reads a timestamp without a zone in the session's TimeZone and stores `timestamptz` as UTC, so a wall-clock text written under one `date.timezone` and read under another names a different instant. Fixing both ends to UTC makes the stored text independent of the PHP and server settings.

### Migrations take a session lock and unique versions

`MigrationExecutor::migrate()` and `rollback()` run while the session holds a lock: `pg_try_advisory_lock(MigrationExecutor::LOCK_KEY)` polled every 100 ms on PostgreSQL (`pg_advisory_lock()` would wait without a bound), `GET_LOCK(MigrationExecutor::LOCK_NAME, timeout)` on MySQL/MariaDB, none on SQLite, which allows one writer per file. The second migrator waits up to `lockTimeoutSeconds` (60) and fails with 5291. The lock is session-scoped because a run spans one transaction per migration; transaction-scoped locks (`pg_advisory_xact_lock`) would be released after the first. `MigrationGenerator` versions are `Ymd_His_u` in UTC, and an existing file is never overwritten (5297).

### Sequence ids, with an allocation size

`#[Id(strategy: 'sequence')]` takes the next value of a sequence when the entity is persisted, so its id is known before the flush, as with Doctrine's `SEQUENCE` generator: `nextval()` on PostgreSQL, `NEXTVAL()` on MariaDB; SQLite fails with 5342 and MySQL, which has no sequences, fails the call. The name defaults to `{table}_{column}_seq`, PostgreSQL's name for a serial column. `allocationSize: n` hands out n ids per `nextval()` (the pooled optimizer); the sequence must be created with `INCREMENT BY n`, the precondition Doctrine documents. An unknown strategy is refused when the metadata is read (5341), and so is an allocation size below 1 (5343). An id set before `persist()` is kept.

### Post-load lifecycle and entity states

`UnitOfWork::postLoad()` runs the behaviors' `onPostLoad()`, then the entity's `#[PostLoad]` methods, for every entity hydrated from a row: repository reads, `stream()`, eager relation loading and a lazy ghost's initialization. As in Doctrine, it waits until the whole result is hydrated: a list read runs it after its last row, an eager load after every related entity is assigned. An entity the IdentityMap already holds is not loaded again and gets no second call. As with Doctrine's postLoad, the snapshot is taken first, so a mapped property the callback changes is written by the next flush. `UnitOfWork::stateOf()` and `Session::stateOf()` return the `EntityState` the ORM had described without exposing.

### A second-level cache of rows

`EntityCache` stores rows, never instances, as Doctrine's second-level cache does: a cached instance would be shared by every reader and changed before any flush. `AbstractRepository::find()` reads through it after an IdentityMap miss and stores the row it reads; a hit is hydrated like a database row, so it yields a managed instance with its snapshot and postLoad. The unit of work evicts the rows of the entities a flush updated, removed, restored or force-deleted after the outermost commit; an insert stores nothing, since the database may fill columns the ORM did not write. `BulkOperator` evicts the class after `update()`, `delete()` and `upsert()`. Eviction rather than an update of the cached row keeps the rule simple and lets the next read take what the database holds. `#[Cacheable(ttl)]` sets an entity's TTL over its region's, and `CacheRegion::$maxItems` evicts the least recently used row. A tenant-scoped entity cannot be cacheable: the key is class and id, and its rows depend on the tenant.

### Post-flush hooks after the outermost commit

`DatabaseConnection::afterCommit()` runs a callback once the outermost transaction commits, at once outside one, and drops it when its level rolls back, as Laravel's after-commit events do. The unit of work runs the cache eviction, the post-callbacks and the postFlush listeners through it, so inside `Session::transactional()` they wait for the outer COMMIT and never see a flush that was rolled back with its transaction. Doctrine runs postPersist, postUpdate and postRemove inside the transaction, before the commit; this ORM runs its post-hooks after it because they are where applications send mail, publish and evict caches. postFlush also receives the domain events the flush wrote, so `DomainEventPublisher` becomes a flush listener that publishes what was committed.

### Schema tooling through the Dialect

The live schema is read through catalog queries the Dialect owns: `information_schema` on PostgreSQL and MySQL, where the mapping's `public` schema means the current database, and the pragma table functions on SQLite, which has no `information_schema`. `SchemaComparator` compares the embedded columns and the `#[Index]` declarations as well; an index is matched by name, so a default name is derived from the table and columns and shortened with a hash past PostgreSQL's 63-character identifier limit. As with columns, live indexes the mapping lacks are left alone. `MigrationGenerator` writes in the Dialect's DDL, and a new table gets its primary key and identity column; a sequence-strategy entity gets its sequence with the allocation size as increment.

### Relations: fetch, cascade, polymorphism

`fetch` takes `RelationLoadMode`. Eager relations load in batch with the entities that hold them, before their postLoad, recursively, stopping where the IdentityMap already holds the targets. Lazy ones follow Doctrine's model with PHP 8.4 lazy objects: a `belongs_to` gets a ghost, kept in the IdentityMap from its creation so a row has one instance, and filled from a row that a repository or an eager load reads anyway; a to-many gets a `LazyCollection`, populated on first use, when the property's type can hold one (an `array` property cannot, and stays loaded on request). A `has_one` cannot be lazy without knowing whether its target exists, so it loads on request or eagerly.

`cascade` follows Doctrine's transitive persistence: persist reaches what memory holds, at `persist()` and again at each flush; remove loads lazy relations, as Doctrine fetches cascaded collections, and schedules the related entities first, so they are deleted before the row they reference. Foreign keys follow the object references, inserts run parents first, and a new entity reachable only through a relation that does not cascade is refused, as Doctrine refuses that flush. Polymorphic relations store a type alias from a `MorphMap`, which `MetadataRegistry` carries so the loader and the unit of work share it; Laravel's custom polymorphic types are the model.

### Single Table Inheritance

`#[Discriminator]` on a root that carries `#[Entity]` maps a class hierarchy to one table, Doctrine's single table inheritance. A row is hydrated as the class its value names and an INSERT writes the value of the entity's class. A query for a class adds `{column} IN (...)` over the values of the class and its subclasses, the root's included, on every read path, as Doctrine's single-table persister does: a row of a value the map lacks, written by a newer release during a rolling deploy for instance, is not read rather than failing every list that meets it. The IdentityMap and the second-level cache key a row by the root, so a row has one instance whichever class finds it, and `find()` of a class the row is not returns null, as Doctrine's `find()` does.

A lazy ghost has one class, fixed before its row is read, so a `belongs_to` whose target has mapped subclasses loads eagerly, as Doctrine does; a ghost of a leaf is filled only from a row of its value. The schema tooling compares the hierarchy through its root and makes the columns a subclass declares nullable, as Doctrine's SchemaTool does. A subclass declares neither `#[Entity]` nor the attributes of the shared table (`#[Discriminator]`, `#[SoftDeletable]`, `#[Cacheable]`), and a parent class may not keep a mapped property private: PHP reflection hides it from the subclasses, which would write their rows without it. Both are refused when the metadata is read (5351, 5350), with a map entry outside the hierarchy or a concrete class without a value (5206).

### Removed instead of applied

`#[SoftDeletable(type:)]` named the stamp's type, which the mapped column already gives; nothing read it, so it is removed rather than applied.

## Amendment — 8.4.0 (2027-01-01): transactions and the cache, and a removal taken back

- **The entity cache waits for the commit.** The eviction already did, but the reads did not. `find()` inside a transaction stored rows that the transaction had changed and then rolled back, and read rows older than its own changes. It does neither now, as `ReadModelQuery::withCache()` since 8.3.0. Storing the rows after the commit was left out: another transaction may have changed them meanwhile.
- **The last call on an entity decides.** `save()` after `remove()` left the removal scheduled, so the flush updated the row and then deleted it; `persist()` scheduled a second INSERT of a row that existed. Both cancel the removal now, with the removals that its cascade scheduled. Doctrine does the same for `persist()` of a removed entity. Refusing the call was the alternative, but an application that removes and then keeps an entity has said what it wants.
- **The generators report what they could not do.** A failed catalog query counted as "no row security", and a failed write as a written file. They are 5221, 5299 and 5355.

## Amendment — 8.4.0 (2027-01-01): which side of a relation gives a foreign key

Three sides can name the row that a key refers to: the property of the key, the `belongs_to` beside it and the collection of a parent that cascades. Doctrine has one owning side and ignores a change to the other. Here the side that changed since the last flush gives the key, and SPEC-001 §8.4 has the order when several did. Until 8.3.0 each flush wrote the key from whatever the relations held, so a side that had only been read undid a change to another, and a parent that the flush inserted gave its key one flush late. `ForeignKeySync` compares each side with what it held at the last flush; it keeps that in weak maps, so no entity lives longer for it.

## Sources

- Doctrine ORM 3.7, Basic Mapping, Identifier Generation Strategies: SEQUENCE "Tells Doctrine to use a database sequence for ID generation"; "The allocationSize specifies by how much values the sequence is incremented whenever the next value is retrieved"; it must never be "larger than the actual sequences INCREMENT BY value". https://www.doctrine-project.org/projects/doctrine-orm/en/3.7/reference/basic-mapping.html
- PostgreSQL, Date/Time Types: "If no time zone is stated in the input string, then it is assumed to be in the time zone indicated by the system's TimeZone parameter"; timestamptz is "stored internally as UTC". https://www.postgresql.org/docs/current/datatype-datetime.html
- PostgreSQL, Advisory Lock Functions (§9.29.10): `pg_try_advisory_lock` "will either obtain the lock immediately and return true, or return false without waiting"; the lock is session-level. https://www.postgresql.org/docs/current/functions-admin.html
- MySQL 8.4, Locking Functions: a GET_LOCK() lock is "released explicitly by executing RELEASE_LOCK() or implicitly when your session terminates"; it is "not released when transactions commit or roll back". https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html
- Doctrine ORM 3.7, Events: "The postLoad event occurs after the entity has been loaded into the current EntityManager from the database"; "The event is deferred until the outermost hydration has finished". https://www.doctrine-project.org/projects/doctrine-orm/en/3.7/reference/events.html
- Doctrine ORM 3.7, Second Level Cache: "Second level cache does not store instances of an entity, instead it caches only entity identifier and values". https://www.doctrine-project.org/projects/doctrine-orm/en/3.7/reference/second-level-cache.html
- Doctrine ORM 3.7, Events: postPersist "will be invoked after all database insert operations […] but before the database transaction has been committed"; postFlush "is called at the end of EntityManager::flush()". https://www.doctrine-project.org/projects/doctrine-orm/en/3.7/reference/events.html
- Doctrine ORM 3.7, Working with Associations: a new entity in a non-cascading association at flush "will produce an Exception and rollback the flush() operation"; with cascade operations "collections and related entities are fetched into memory (even if they are marked as lazy)". https://www.doctrine-project.org/projects/doctrine-orm/en/3.7/reference/working-with-associations.html
- Doctrine ORM 3.7, Extra Lazy Associations: the collection "is populated the first time its accessed". https://www.doctrine-project.org/projects/doctrine-orm/en/3.7/tutorials/extra-lazy-associations.html
- PHP manual, Lazy Objects: a lazy ghost initializes "when its state is observed or modified for the first time". https://www.php.net/manual/en/language.oop5.lazy-objects.php
- Laravel, Events: events dispatched inside a transaction can "wait until the outermost transaction commits"; a rollback discards them. https://laravel.com/go/docs/events
- MariaDB, NEXT VALUE FOR: "NEXT VALUE FOR sequence", "NEXTVAL(sequence_name)". https://mariadb.com/docs/server/reference/sql-structure/sequences/sequence-functions/next-value-for-sequence_name
- Doctrine ORM 3.7, Inheritance Mapping: Single Table Inheritance is "an inheritance mapping strategy where all classes of a hierarchy are mapped to a single database table"; the discriminator map "has to declare all non-abstract entity classes that exist in that particular inheritance hierarchy"; a to-one target "is preferable for performance reasons that it be a leaf entity (ie. have no subclasses)", otherwise the referred-to entities "will always be loaded eagerly"; "No table joins are required, only a WHERE clause listing the type identifiers"; "all columns that are not in the root entity but in any of the different sub-entities has to allow null values". https://www.doctrine-project.org/projects/doctrine-orm/en/3.7/reference/inheritance-mapping.html
- Doctrine ORM source, branch 3.8.x (commit 516e538): `EntityManager::find()` and `getReference()` look the id up under `$class->rootEntityName` and answer null for an instance of another class; `SingleTablePersister::getSelectConditionDiscriminatorValueSQL()` selects the class's value and its subclasses'; `SchemaTool` sets `notnull` to false on a single-table subclass's columns. https://github.com/doctrine/orm/tree/3.8.x/src
- PHP 8.4, checked in this toolchain: `ReflectionClass::getProperties()` of a subclass omits its parents' private properties, and `new ReflectionProperty($child, 'x')` throws for a parent's private `$x`. API reference: https://www.php.net/manual/en/reflectionclass.getproperties.php

## Consequences

- Rows written earlier under a zone other than UTC need a one-off conversion.
- A migrator that cannot get the lock in time fails instead of applying migrations a running migrator is applying.
- Sequence values are not transactional: a rolled-back flush leaves a gap, and an allocation size leaves the unused part of a block when the process ends.
- A query for a class of a single-table hierarchy carries an `IN` list of discriminator values, root included; an index on the discriminator column serves it.
- A relation declared on a hierarchy's root loads once per subclass present in a result, since entities are grouped by class.
