# V4.4.1 Deep Review — Defect Catalog

## P0 — Runtime / Data Corruption / Resource Leak

### P0-1  flush() — behaviors/preFlush throw → reset() never called → UoW stays dirty
File: src/UnitOfWork/UnitOfWork.php
The `try{}catch{}finally{reset()}` block starts ONLY after `beginTransaction()`.
`runPrePersist`, `runPreUpdate`, and `firePreFlush` all run outside this try block.
If any of them throws:
  - `beginTransaction()` was never called
  - the catch clause (which calls `rollBack()` on depth=0) is never reached
  - `finally{reset()}` is never reached → UoW stays dirty indefinitely
  - Re-calling `flush()` replays the same entities → duplicate side-effects or infinite loop
Fix: wrap the outer section (behaviors → preFlush → TX → SQL) in an outer try/finally
that always calls reset().

### P0-2  stream() — early generator abandonment leaks RLS transaction
File: src/Repository/AbstractRepository.php
`commitStreamTransaction()` sits AFTER the foreach loop, not in a finally.
If the caller breaks early (or the generator is GC'd without exhaustion):
  - commitStreamTransaction() is never reached
  - The catch only fires for Throwable; generator abandonment triggers neither
  - For RLS-enabled entities this leaves a live transaction open
  - In Swoole/RoadRunner workers this leaks the connection slot
Fix: use a $committed flag + try/finally so rollback fires on all non-commit paths.

### P0-3  hydrateAndTrack() — composite PK uses only idColumn scalar key
File: src/Repository/AbstractRepository.php:498
`$idCol = $this->classMetadata->idColumn->columnName;`
`$idVal = $row[$idCol] ?? null;`
For composite-PK entities extractIdentity() should be used.
With the current code:
  - IdentityMap key is the first PK column value only → wrong identity
  - Subsequent findAll calls for the same entity skip the cache and re-hydrate
  - save() compares identity incorrectly → schedules INSERT instead of UPDATE
Fix: use `$this->classMetadata->extractIdentity($row)` as the identity key.

## P1 — Correctness

### P1-1  paginate() — composite-PK cursor uses only idColumn (silent wrong results)
File: src/Repository/AbstractRepository.php:193,203,214
Cursor ORDER BY and extraction hardcode `idColumn.columnName`.
For composite-PK entities this produces:
  - Partial sort (first PK col only) → non-deterministic pages
  - Cursor captures only one PK column → WHERE clause misses rows
Fix: throw InvalidArgumentException when paginate() is called on a composite-PK entity
(cursor pagination with composite PKs requires row-value syntax; ADR-ORM-018 applies).

### P1-2  RelationLoader::extractId() — uses idColumn.propertyName only
File: src/Relation/RelationLoader.php:326
For composite-PK parent entities, only the first PK column value is read.
This affects hasOne, hasMany, belongsToMany parent-ID extraction — related entities
are distributed to wrong parents or dropped entirely.
Fix: throw MappingException for composite-PK parents in relations (unsupported in V4.x).
Composite-PK entities as relation *targets* are also unsupported in the current schema.

### P1-3  RelationLoader::hydrateRelated() — uses idColumn.columnName for IdentityMap
File: src/Relation/RelationLoader.php:350
For composite-PK target entities the IdentityMap key is the first PK col only.
Fix: use `$meta->extractIdentity($row)` consistently.

### P1-4  scheduleInsert() — no readOnly guard
File: src/UnitOfWork/UnitOfWork.php:82
scheduleDelete() and scheduleForceDelete() both check `$meta->readOnly` and throw
EntityNotFoundException::readOnlyMutation(). scheduleInsert() and scheduleUpdate() do not.
Result: persist() on a readOnly entity silently queues and executes an INSERT.
Fix: add readOnly guard to both scheduleInsert() and scheduleUpdate().

## P2 — Dead Code / Stale Docs

### P2-1  MappingException::unknownRelationType(string $type, string $class) — dead factory
Declared with 2 params, never called anywhere. The active factory is
unsupportedRelationType(string $type). Remove dead factory.

### P2-2  RelationLoader::loadHasOne() — dead $idCol variable
`$idCol = $parentMeta->idColumn->columnName` is assigned but never read after
extractParentIds() (which uses extractId() internally). Remove.

### P2-3  MappingException::ambiguousId() — stale V4.0 message
"composite PKs not supported in V4.0" is stale — composite PK added in V4.4.
Update message to direct developers to use #[CompositeId].
