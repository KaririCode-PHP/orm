# KaririCode\ORM V4.4 — Gap Completion

## Gaps
- [ ] G-09: Query result cache (ReadModelQuery + CacheDriver)
- [ ] G-12: Composite PK (ClassMetadata + AttributeReader + UoW + Hydrator + IdentityMap + Repository)
- [ ] G-13: pre/postFlush events (FlushListener + FlushListenerRegistry + UoW)
- [ ] G-14: Connection health-check / auto-reconnect (RetryPolicy + Connection)
- [ ] G-15: Schema reverse mapping / EntityGenerator

## Infrastructure
- [ ] MigrationGenerator: detect #[Auditable] and emit createTableDdl()
- [ ] composer.json → 4.4.0

## Implementation order
1. G-14 (no deps) → 2. G-09 (no deps) → 3. G-13 (no deps) → 4. MigrationGenerator fix
5. G-15 (needs SchemaManager) → 6. G-12 (touches most files, last)
