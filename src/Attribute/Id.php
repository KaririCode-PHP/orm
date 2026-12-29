<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Id ───────────────────────────────────────────────────────────────

/**
 * Marks the property that holds the entity's single-column primary key.
 *
 * 'assigned' (the default) inserts the value the application set, the
 * usual choice for UUIDs created in the constructor. 'identity' leaves the
 * column out of the INSERT and reads the generated value back with
 * lastInsertId(sequenceName) — PostgreSQL needs the sequence name of a
 * SERIAL column. 'sequence' takes the next value of a database sequence
 * when the entity is persisted, so the id is known before the flush:
 * nextval() on PostgreSQL, NEXTVAL() on MariaDB. sequenceName defaults to
 * {table}_{column}_seq (schema-qualified outside 'public'). With
 * allocationSize n > 1, one nextval() hands out n ids, which needs a
 * sequence created with INCREMENT BY n (the pooled optimizer).
 *
 * Preconditions: exactly one property carries it (MappingException
 * otherwise), or two or more carry #[CompositeId] instead. The strategy is
 * one of the three above (5341) and allocationSize is at least 1 (5343);
 * SQLite and MySQL have no sequences (5342 on SQLite; MySQL fails the
 * NEXTVAL() call). A #[Column] on the same property names the column and
 * its type; otherwise snake_case and the inferred type apply. The id is
 * never updated, and an id set before persist() is kept.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id(strategy: Id::SEQUENCE, sequenceName: 'orders_id_seq', allocationSize: 50)]
 *     public int $id;
 * }
 *
 * $id = (new AttributeReader())->read(Order::class)->idColumn;
 *
 * assert($id->idStrategy === 'sequence' && $id->sequenceName === 'orders_id_seq');
 * assert($id->allocationSize === 50);
 * ```
 *
 * References: ADR-001, ADR-018; SPEC-001 §3.1, §4.1; Doctrine ORM 3.7,
 * Basic Mapping (identifier generation strategies).
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Id
{
    public const string ASSIGNED = 'assigned';
    public const string IDENTITY = 'identity';
    public const string SEQUENCE = 'sequence';

    public function __construct(
        public readonly string $strategy = self::ASSIGNED,
        public readonly ?string $sequenceName = null,
        public readonly int $allocationSize = 1,
    ) {}
}
