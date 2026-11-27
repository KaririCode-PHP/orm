# KaririCode ORM V4.5.1 — Deep Review Round 3

## Confirmed Bugs

- [x] **B8** (P0 SECURITY): `QueryBuilder::buildWhereClause()` — a top-level `OR` inside a
  composed Specification breaks out of the AND-chain due to SQL operator precedence.
  `WHERE deleted_at IS NULL AND (a) OR (b)` parses as `(deleted_at IS NULL AND a) OR (b)` —
  soft-deleted and cross-tenant rows leak through the OR branch. Fix: wrap every condition
  body in parentheses.

- [x] **B9** (P0): Version property not hydrated. `AttributeReader` reads `#[Version]` into
  `versionProperty`/`versionColumn` but never adds it to `columns`, so `ReadonlyHydrator`
  never writes it. Loaded entities always have version = default (0), making optimistic
  locking compare against a stale in-memory version. The OptimisticLockTest masks this by
  manually constructing metadata with version in `columns`.

- [x] **B10** (P1): `UnitOfWork::executeSoftDelete()` uses `SET deleted_at = NOW()` —
  not portable to SQLite (which the SqliteDialect claims to support). Also the in-memory
  stamp uses a different `DateTimeImmutable` than the DB `NOW()`. Fix: bind a PHP-computed
  timestamp parameter and reuse it for the in-memory stamp.

- [x] **B11** (P1): `UnitOfWork::executeInsert()` — for `#[Id(strategy: 'identity')]`
  (DB-generated SERIAL), the generated ID is never read back via `lastInsertId()`. The
  entity keeps its default ID and is never registered in the IdentityMap. Fix: read
  `lastInsertId()` for identity-strategy PKs and stamp the entity.

- [x] **B12** (P2 doc): `Contract\FlushListener` doc says postFlush exceptions are
  "swallowed and logged", but `FlushListenerRegistry::firePostFlush()` collects and
  rethrows an aggregate. Align the contract doc to the actual (better) behavior.

## Improvement

- [~] **I1** (deferred — reset() in flush() finally would wipe a mid-flush trackManaged; would require post-commit re-tracking): `executeInsert()` should call `trackManaged()` after INSERT so a persist→flush
  followed by a mutation→flush produces a minimal UPDATE instead of a full-column UPDATE.

## Added in this round

- [x] **B13**: EntityGenerator emitted `readonly` version/soft-delete properties with default values — invalid PHP (readonly forbids defaults) and unstampable by the ORM. Now emitted as mutable. Documented mutability in #[Version] and #[SoftDeletable].
