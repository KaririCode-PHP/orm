# ADR-008: Cursor-Based Pagination

**Status:** Accepted; amended 2026-12-28 (the cursors that 8.3.0 refuses) and 2027-01-01 (an ORDER BY with expressions)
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
- A cursor is opaque by convention only: it is base64url JSON, which a client can read and change, so the server trusts nothing in it.
- Composite cursors handle any ORDER BY combination.
- Cannot jump to arbitrary page N — cursor-only navigation.
- Cursors are client-controlled input. Cursor COLUMNS always come from the server (the primary key for repositories; `$cursorColumns` or the ORDER BY for read models); only VALUES are read from the cursor, as bound parameters. Unknown or missing keys are rejected, so a forged cursor cannot compare arbitrary (even unexposed) columns.
- The keyset expansion uses a distinct placeholder per occurrence (MySQL native prepares reject repeated names) and honours each column's ORDER BY direction.

## Amendment — 8.3.0 (2026-12-28)

8.3.0 refuses with `InvalidCursorException` (5230) some cursors that 8.2.1
accepted. This is its exception to Specification 4.11.0 §32.3, for security:

- `CompositeCursorPage::decodeCursor()` refuses a cursor that is malformed or holds
  no value. It returned an empty map, which `buildWhereFragment()` takes for the
  first page, so a changed cursor read the list from its start.
- `CompositeCursorPage::buildWhereFragment()`, `ReadModelQuery::cursorPaginate()` and
  `paginate()` refuse a list or a map as the value of a sort column. It was bound as
  the text `Array`, with a PHP warning.
- `paginate()` refuses a null id, which gave an empty page.

To the letter, the promise would keep these faults until 9.0.0. A cursor that 8.2.1
wrote is accepted as before, except one whose sort column is a date: it is refused
now, and it did not lead to the next page in 8.2.1 either.

## Amendment — 8.4.0 (2027-01-01): an ORDER BY with expressions

The cursor is a comparison in the WHERE. `ReadModelQuery::cursorPaginate()` left
the expressions of the ORDER BY out of it, so with `LOWER(name), id` the pages
followed the id and the rows the name: some came twice, others never. The alias of
an aggregate was compared as if it were a column, which the database refuses, or
takes for the column of that name.

- A cursor is refused (`CursorRequiresOrderByException`, 5223) when an expression, or
  the alias that `select()` gives to one, comes before a column of the ORDER BY.
  After the columns it is left out as before: they are unique, so it orders nothing.
- `$cursorColumns` still names the columns, and then the caller answers for them.

A cursor over an expression would need it in the WHERE, and one over an aggregate in
the HAVING, with a value that the read model holds unchanged. Order by a stored or
generated column instead.
