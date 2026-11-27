# KaririCode ORM V4.1 — Deep Review Findings (13 issues)
## P0: 5 | P1: 5 | P2: 3

### P0-1  BulkOperator::executeChunkUpdate — PDO named param reuse
### P0-2  RelationLoader::loadLazy — implicit $this capture in ghost closure
### P0-3  RelationLoader::loadBelongsTo — FK column→property reverse lookup
### P0-4  AbstractRepository::find — stale soft-deleted entity from IdentityMap
### P0-5  MigrationGenerator — generated file missing strict_types + namespace

### P1-1  UnitOfWorkInterface missing scheduleForceDelete
### P1-2  SchemaManager::typesMatch — str_contains false positives
### P1-3  SchemaManager — unused SoftDeletable import
### P1-4  ReadonlyHydrator — dead setAccessible(true) calls (PHP 8.1+ no-op)
### P1-5  UnitOfWork::executeUpdate — double ReflectionClass instantiation

### P2-1  BulkOperator::executeChunkUpdate — CASE WHEN without ELSE
### P2-2  UnitOfWork::flush — unnecessary empty transactions from managed-only state
### P2-3  QueryBuilder WHERE assembly comment misleading
