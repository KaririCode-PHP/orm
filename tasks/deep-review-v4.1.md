# KaririCode ORM V4.1 — Deep Review Report
# 19 issues | P0: 6 | P1: 8 | P2: 5

---

## P0 — Correctness (production failures)

### P0-1 · TenantConnectionFactory::withTenantTransaction — RLS transaction leak
**File:** src/Connection/TenantConnectionFactory.php:57,88

Root cause: `get(rlsRequired=true)` calls `beginTransaction()` when not in a TX, bumping depth to 1.
Back in `withTenantTransaction`, `$ownedTransaction = !conn->inTransaction() = !true = false`.
Neither commit nor rollback is ever called for this transaction.
In persistent workers (Swoole / RoadRunner) this leaks an open transaction per RLS read, eventually
exhausting the connection. In FPM the leftover TX is rolled back on PDO destruct but this is
unreliable and hides intent.

**Fix:** `get()` must not open transactions. Extract the `beginTransaction + setTenantId` sequence
into `withTenantTransaction` itself, or track whether `get()` opened the transaction and return
that flag to the caller.

---

### P0-2 · BulkOperator::executeChunkUpdate — PDO named param collision
**File:** src/Bulk/BulkOperator.php:200–218

Root cause: The inner CASE WHEN loop produces `$bindings["id_{$rowIdx}"]` for each row.
`$idParams["id_{$rowIdx}"]` then produces the same keys. `array_merge($bindings, $idParams)`
results in params `:id_0`, `:id_1` appearing in both the CASE WHEN clause and the WHERE IN clause.
With `ATTR_EMULATE_PREPARES=false` (set in Connection::connect()), PDO/pgsql rejects duplicate
named parameters and throws a PDOException.

**Fix:** Use distinct prefixes: `ck_{$colName}_{$rowIdx}` for CASE WHEN row ids, `wk_{$rowIdx}`
for WHERE IN ids.

---

### P0-3 · RelationLoader::loadLazy — implicit $this capture in ghost closure
**File:** src/Relation/RelationLoader.php:104

Root cause: The closure has explicit `use ($targetMeta, $idCol, $foreignKeyValue, $connection,
$hydrator, $identityMap)` but then calls `$this->columnToProperty($col)` inside the body. PHP
captures `$this` implicitly, creating a closure→RelationLoader→closure reference cycle. The
lazy ghost never releases the RelationLoader.

**Fix:** Make `columnToProperty()` a `private static` function. Call it as
`self::columnToProperty($col)` inside the closure, eliminating the `$this` capture entirely.

---

### P0-4 · AbstractRepository::find — stale soft-deleted entity returned from IdentityMap
**File:** src/Repository/AbstractRepository.php:75–78

Root cause: After a soft-delete flush, `executeSoftDelete` stamps `deletedAt` on the entity in
memory but does NOT remove it from the IdentityMap. A subsequent `find($id)` call (same request)
hits the IdentityMap at line 75 and returns the entity with `deletedAt` populated, bypassing the
DB check. Callers expecting `null` receive a "deleted" entity.

**Fix:** When `isSoftDeletable() && !$includeTrashed`, check the entity's `softDeleteColumn`
property before returning from IdentityMap. If the property is non-null, skip the map and
re-query the DB (which returns null due to the `IS NULL` filter).

---

### P0-5 · EntityManager::restore() — non-transactional UPDATE, not atomic with flush()
**File:** src/EntityManager.php:88–105

Root cause: `restore()` issues `$this->connection->execute()` directly — no `beginTransaction`,
no `commit`, no UoW scheduling. PDO auto-commits the UPDATE immediately. If the caller later calls
`flush()` and it throws, the entity is restored in the DB but the domain changes are not persisted.
Also inconsistent: `remove()` goes through UoW (deferred) but `restore()` fires immediately.

**Fix:** Route restore through UoW — schedule a managed update that sets `softDeleteColumn = null`
as part of the normal flush cycle, identical to how `executeSoftDelete` works in reverse. Add
`scheduleRestore(EntityInterface $entity): void` to UoW.

---

### P0-6 · UnitOfWorkInterface — missing scheduleForceDelete
**File:** src/Contract/UnitOfWorkInterface.php

Root cause: `EntityManager::forceDelete()` calls `$this->uow->scheduleForceDelete()` typed on the
concrete `UnitOfWork`. `getUnitOfWork()` returns `UnitOfWorkInterface` — callers who hold the
interface cannot call `scheduleForceDelete()`. Any mock implementing `UnitOfWorkInterface` is
missing this method, making the `forceDelete` path untestable via the interface contract.

**Fix:** Add `scheduleForceDelete(EntityInterface $entity): void` to `UnitOfWorkInterface`.

---

## P1 — Design / Semantic Issues

### P1-1 · DomainEventPublisher::$dispatcher — typed as `mixed`, no callable enforcement
**File:** src/Event/DomainEventPublisher.php:45

`private readonly mixed $dispatcher` accepts any value. Non-callable values produce a fatal error
only at dispatch time, not at construction. PHP supports `callable` as a property type since 8.1
for non-readonly properties (readonly + callable is disallowed due to PHP's callable variance
rules). Workaround: use `\Closure` which is a proper type and works with readonly.

**Fix:** Change to `private readonly \Closure $dispatcher`. Callers must wrap lambdas with
`\Closure::fromCallable()` if needed, or pass closures directly (already the common pattern).

---

### P1-2 · ReadModelQuery::count() — unused $saved variable
**File:** src/ReadModel/ReadModelQuery.php:196

`$saved = $this->selectExpr;` is assigned but never read. Likely a leftover from a refactoring
that switched from a mutable approach (save/restore) to clone-based. Dead code.

**Fix:** Remove the assignment.

---

### P1-3 · ReadonlyHydrator — dead setAccessible(true) (PHP 8.1+, RFC: Make reflection setAccessible a no-op)
**File:** src/Hydration/ReadonlyHydrator.php:97,106,153,185,194,205

`ReflectionProperty::setAccessible(true)` has been a no-op since PHP 8.1. The project targets
PHP 8.4. Six calls add noise and mislead readers into believing this is load-bearing for readonly
property access.

**Fix:** Remove all six `setAccessible(true)` calls.

---

### P1-4 · SchemaManager — unused SoftDeletable import
**File:** src/Schema/SchemaManager.php:7

`use KaririCode\ORM\Attribute\SoftDeletable;` — never referenced in the file.
`softDeleteColumn` is accessed via `ClassMetadata::$softDeleteColumn` directly.

**Fix:** Remove the import.

---

### P1-5 · SchemaManager::typesMatch — str_contains fallback causes false positives
**File:** src/Schema/SchemaManager.php:239

After the equivalence map loop, `str_contains($live, $mapped) || str_contains($mapped, $live)`
produces incorrect matches: 'BIGINT' contains 'INT', 'CHARACTER VARYING' contains 'CHAR',
'DOUBLE PRECISION' contains 'DOUBLE'. These are semantically distinct types that SchemaManager
would incorrectly treat as equivalent, suppressing needed migrations.

**Fix:** Remove str_contains fallback entirely. Extend the equivalence map with all known
PostgreSQL aliases: BIGINT/INT8, SMALLINT/INT2, REAL/FLOAT4, CHARACTER VARYING/VARCHAR, etc.

---

### P1-6 · UnitOfWork::executeUpdate — two ReflectionClass instantiations for same entity
**File:** src/UnitOfWork/UnitOfWork.php:285,314

When optimistic locking is active, `executeUpdate` creates `new \ReflectionClass($entity)` twice:
once to read `$currentVersion` (line 285) and once to bump the in-memory version (line 314).
`ReflectionClass` construction is non-trivial; duplicate instantiation on every flush for every
locked entity is wasteful.

**Fix:** Assign once at line 285 and reuse: `$versionRef = new \ReflectionClass($entity);
$versionProp = $versionRef->getProperty($meta->versionProperty);` — use `$versionProp` for both
read and write.

---

### P1-7 · RelationLoader::loadBelongsTo — FK column→property lookup bypasses ClassMetadata
**File:** src/Relation/RelationLoader.php:181

`$this->columnToProperty($relMeta->foreignKey)` does naive `author_id → authorId` string
transformation. ClassMetadata's `#[Column]` mapping allows any property name for any column —
the PHP property could be named `$authorRef`, `$writtenBy`, or anything. The lookup silently
falls through `$ref->hasProperty($fkProp)` returning false, and every parent entity gets
`null` for the relation property.

**Fix:** Add `ClassMetadata::propertyForColumn(string $columnName): ?string` — iterates
`$this->columns` checking `$col->columnName === $columnName`, returns `$col->propertyName`.
Use this in `loadBelongsTo` instead of `columnToProperty`.

---

### P1-8 · MigrationGenerator — generated class in global namespace
**File:** src/Migration/MigrationGenerator.php:188 (renderTemplate)

Generated files have `declare(strict_types=1)` ✓ but classes are emitted in the global
namespace. Any project running multiple ORM instances, or with class discovery scanning the
`migrations/` directory, risks class name collisions. Also fails `psalm --strict` analysis
which expects all classes to be in namespaces.

**Fix:** Accept an optional `string $namespace` parameter in `generate()`, defaulting to
`'App\Migration'`. Emit `namespace {$namespace};` in the template.

---

## P2 — Code Quality

### P2-1 · BulkOperator::executeChunkUpdate — CASE WHEN without ELSE (implicit NULL on miss)
**File:** src/Bulk/BulkOperator.php:211

`CASE {$idCol} WHEN :ck_0 THEN :val_0 END` with no ELSE clause evaluates to NULL for any
row whose id is not in the CASE (e.g., a row inserted between the entity snapshot and the UPDATE
window). The UPDATE silently sets the column to NULL on those rows.

**Fix:** Append `ELSE {$colName}` (identity ELSE) to each CASE expression:
`CASE {$idCol} WHEN :ck_0 THEN :val_0 ELSE {$colName} END`

---

### P2-2 · UnitOfWork::flush — unnecessary open transaction when no actual changes exist
**File:** src/UnitOfWork/UnitOfWork.php:122,212

`isEmpty()` returns false when `managedEntities !== []`. Every `findAll()` / `find()` call adds
entities via `trackManaged()`. A subsequent `flush()` with zero dirty entities still opens and
commits an empty transaction — wasted round-trips in read-heavy paths.

**Fix:** Add a dirty-check fast-path at the top of `flush()`:
after copying the arrays, if `newEntities === []` and `removedEntities === []` and
`forceDeleteEntities === []`, do a quick dirty scan of managedEntities via SnapshotComparer;
if nothing is dirty, return early without opening a transaction.

---

### P2-3 · QueryBuilder::where() 'first' semantics silently ignored by build()
**File:** src/Query/QueryBuilder.php:60,268

`where()` passes `$first=true` to `addCondition()`, which suppresses the AND/OR prefix
regardless of whether conditions already exist. The `build()` loop compensates by detecting
unprefixed conditions and prepending AND. This creates a silent contract: `addCondition`'s
`$first` parameter does NOT mean "this is the first condition in the builder" — it means "I'm
`where()`, not `andWhere()`". The comment in build() partially explains this but the design is
confusing.

**Fix:** Remove the `$first` parameter from `addCondition`. `where()` and `andWhere()` should
be identical (both append AND-prefixed conditions). The first condition in the chain naturally
has no prefix because `build()` handles it at `$i === 0`. This eliminates the asymmetry.

---

### P2-4 · ReadModelQuery — missing orWhere() (all conditions always AND-joined)
**File:** src/ReadModel/ReadModelQuery.php

`buildSql()` always joins conditions with `implode(' AND ', $this->conditions)`. There is no way
to compose OR conditions. For a read-model query builder targeting arbitrary SQL (including
complex reporting), OR support is essential.

**Fix:** Store conditions as `array{sql: string, boolean: 'AND'|'OR'}` pairs, or accept raw
SQL strings with explicit boolean prefixes. Simplest: add `orWhere(string $condition,
array $bindings = []): static` that prefixes conditions with `OR` during join.

---

### P2-5 · SecondLevelCache::invalidateClass — prefix collision risk across classes in same region
**File:** src/Cache/SecondLevelCache.php:104

`$prefix = $region->cacheKey($class, '')` produces `"default:App_Entity_Product:"`.
`str_starts_with($key, $prefix)` would also match a hypothetical
`"default:App_Entity_ProductVariant:..."` key in the same region. Class names that share
a prefix are incorrectly mass-invalidated.

**Fix:** The `cacheKey()` separator is already `:` after the id, and the class slug uses `_`
for namespace separators. The collision only occurs if one FQCN is a strict prefix of another
AND both are in the same region. Low probability but correctible: use the full class slug with a
terminating `:` as the prefix check — which is already what `cacheKey(class, '')` returns.
The real fix is confirming the prefix ends with `:` before the empty id — which it does. This
is safe as-is but worth a comment.

Actually: `cacheKey('App\Entity\Product', '')` → `"default:App_Entity_Product:"`.
`cacheKey('App\Entity\ProductVariant', '123')` → `"default:App_Entity_ProductVariant:123"`.
`str_starts_with("default:App_Entity_ProductVariant:123", "default:App_Entity_Product:")` = true. 
CONFIRMED collision. Fix: append a sentinel after the class slug in cacheKey:
`"{$name}:{$classSlug}::{$id}"` (double colon before id).

