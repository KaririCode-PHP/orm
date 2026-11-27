# V4.4.0 Deep Review — Defect Catalog

## P0 — Runtime / Silent Data Corruption

### P0-1 ReadonlyHydrator::hydrate() — composite PK cols 1..n never written
- File: src/Hydration/ReadonlyHydrator.php:51
- Only writes `$metadata->idColumn` (= compositeIdColumns[0]).
- Columns [1..n] never hydrated → uninitialized readonly props → TypeError on access.
- Fix: iterate allIdColumns() instead of only idColumn.

### P0-2 ReadonlyHydrator::extract() — composite PK cols 1..n never extracted
- File: src/Hydration/ReadonlyHydrator.php:77-81
- Only extracts idColumn.columnName. Composite columns [1..n] absent from returned row.
- UoW WHERE bindings for composite cols bind null → all UPDATE/DELETE match wrong rows.
- Fix: iterate allIdColumns() in extract().

### P0-3 ReadModelQuery::get() — withCache(ttl) without explicit tag silently disables caching
- File: src/ReadModel/ReadModelQuery.php, get() gate
- Gate: `$cacheKeyTag !== null`. withCache(60) leaves $cacheKeyTag=null → cache never activates.
- Fix: auto-generate key tag from readModelClass when $keyTag is null in withCache().

### P0-4 UnitOfWork::flush() — preFlush fires INSIDE the transaction, not before it
- File: src/UnitOfWork/UnitOfWork.php
- beginTransaction() is called BEFORE firePreFlush().
- Contract (ADR-ORM-023): "before the transaction starts". Violated.
- preFlush listeners issue reads within flush TX; recursive flush triggers SAVEPOINTs not TX.
- Fix: move beginTransaction() to after firePreFlush().

## P1 — Correctness / Developer Experience

### P1-1 EntityGenerator — generated entities do not implement Entity interface
- File: src/Schema/EntityGenerator.php render()
- No `use KaririCode\ORM\Contract\Entity;` or `implements Entity` in output.
- Generated entity cannot be used with AbstractRepository, UnitOfWork, etc.
- Fix: add import + interface to rendered class.

### P1-2 UnitOfWork — dead $idCol variable in executeRestore, executeSoftDelete, executeDelete
- After composite PK patch, $idCol = $meta->idColumn->columnName is set but never used.
- (executeUpdate legitimately uses $idCol for audit log + OptimisticLockException — keep there)
- Fix: remove from the three methods that no longer reference it.

### P1-3 FlushListenerRegistry::firePostFlush — $chain PHPStan null-throw
- After loop, $chain is RuntimeException|null per static analysis (safely non-null at runtime).
- Fix: restructure to avoid the nullable throw.

### P1-4 MigrationGenerator::buildDownSql — no DROP for audit tables
- buildUpSql emits CREATE TABLE ... audit_log. buildDownSql has no corresponding DROP TABLE.
- Running down() leaves audit tables orphaned.
- Fix: collect audit table names in buildDownSql and emit DROP TABLE IF EXISTS.

## P2 — Minor / Dead Code

### P2-1 EntityGenerator::render() — $hasTenantId computed but never used
- Fix: remove dead variable.
