# ADR-001: Attribute-Only Mapping

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

ORM metadata mapping has three common approaches: XML files (Doctrine 2), YAML files (Doctrine 2 alt), and PHP attributes (Doctrine 3, Cycle ORM). The choice affects DX, discoverability, refactoring safety, and tooling support.

Doctrine's experience over 15 years shows that XML/YAML mapping drifts from the entity class — developers modify the entity but forget to update the mapping file. The feedback loop is broken: errors surface at runtime, not at the class definition.

## Decision

Use PHP 8.4 attributes exclusively. No XML, no YAML, no DSL. The `AttributeReader` class is the sole source of mapping information, producing immutable `ClassMetadata` objects cached in `MetadataRegistry` for the process lifetime.

```php
#[Entity(table: 'orders', rlsEnabled: true)]
#[SoftDeletable(column: 'deleted_at', cascade: ['items'])]
final class Order implements Entity
{
    #[Id(strategy: 'assigned')]
    public readonly string $id;

    #[Column(type: 'uuid')]
    public readonly string $tenantId;

    #[Version]
    public int $version = 0;

    #[Relation(type: 'has_many', targetEntity: OrderItem::class, foreignKey: 'order_id')]
    public array $items = [];
}
```

## Alternatives Considered

- **XML mapping (Doctrine 2 style):** Rich tooling, but mapping drift is endemic. Rejected.
- **Fluent PHP builder (Cycle ORM style):** Expressive but lives in separate files — same drift problem as XML. Rejected.
- **Convention-only (ActiveRecord style):** Too magical — no explicit control over column names, types, or strategies. Rejected.
- **Hybrid (attributes + XML override):** Complexity without proportional benefit. Rejected.

## Consequences

- Mapping lives next to the code it describes — zero drift by construction.
- IDE support: autocompletion on attribute parameters, click-through to attribute class.
- Refactoring-safe: renaming a property in the IDE updates the `#[Column]` site simultaneously.
- No runtime XML/YAML parsing overhead.
- Trade-off: entities carry framework annotations — acceptable for the KaririCode ecosystem where entities are ORM-managed POPOs.

## References

- Doctrine ORM 3.0 — removed XML/YAML drivers, attributes-only
- Cycle ORM — PHP annotation/attribute mapping
- PHP RFC: Attributes (php.net/rfc/attributes_v2)
