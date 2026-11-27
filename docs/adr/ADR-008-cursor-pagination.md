# ADR-008: Cursor-Based Pagination

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

OFFSET-based pagination degrades to O(offset) on large datasets — PostgreSQL must scan and discard rows before the offset. API consumers frequently paginate through large notification or event lists.

## Decision

Provide two cursor pagination strategies:

1. **CursorPage** — Single-column cursor (primary key). Simple, works for most cases.
2. **CompositeCursorPage** — Multi-column cursor (e.g., `created_at DESC, id ASC`). Required for reverse-chronological feeds.

Both use the over-fetch pattern: query `LIMIT + 1` rows, detect `hasMore`, strip the extra. Cursors are base64url-encoded JSON — opaque to API consumers.

`CompositeCursorPage` generates portable WHERE fragments using the expanded form `(col1 < :c1) OR (col1 = :c1 AND col2 > :c2)` rather than row-value syntax `(a,b) < (:a,:b)`, because SQLite does not support the latter.

## Alternatives Considered

- **OFFSET/LIMIT only:** O(offset) performance. Rejected for large datasets.
- **Keyset with row-value syntax:** Not portable to SQLite. Rejected as default.
- **Seek method (Markus Winand):** Equivalent to our implementation — we use the same underlying technique with a friendlier API.

## Consequences

- O(1) pagination regardless of page depth.
- Opaque cursors prevent client-side tampering.
- Composite cursors handle any ORDER BY combination.
- Cannot jump to arbitrary page N — cursor-only navigation.
- Cursors are client-controlled input. Cursor COLUMNS always come from the server (the primary key for repositories; `$cursorColumns` or the ORDER BY for read models); only VALUES are read from the cursor, as bound parameters. Unknown or missing keys are rejected, so a forged cursor cannot compare arbitrary (even unexposed) columns.
- The keyset expansion uses a distinct placeholder per occurrence (MySQL native prepares reject repeated names) and honours each column's ORDER BY direction.
