<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

use KaririCode\ORM\Core\Query\SqlFragment;

// ── ClassMetadata ────────────────────────────────────────────────────

/**
 * Everything the ORM knows about one entity class: table, id, columns,
 * relations, embedded objects, callbacks and the options of its
 * attributes, plus the column lists each statement writes.
 *
 * insertableColumns() gives an assigned or sequence id (all key columns
 * when composite) and the insertable, non-generated columns;
 * updatableColumns() the updatable, non-generated ones. extractIdentity()
 * reads the id from an extracted row: a scalar, or an array of column =>
 * value for a composite key. qualifiedTable() omits the 'public' schema,
 * and idSequence() names the sequence of a sequence id.
 *
 * Preconditions: built by AttributeReader; application code reads it.
 *
 * Thread-safety: immutable once built; MetadataRegistry shares one instance
 * per class.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 *
 * #[Entity(table: 'orders', schema: 'billing')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column(name: 'buyer_email')] public string $email;
 * }
 *
 * $meta = (new MetadataRegistry(new AttributeReader()))->get(Order::class);
 *
 * assert($meta->qualifiedTable() === 'billing.orders');
 * assert($meta->propertyForColumn('buyer_email') === 'email');
 * ```
 *
 * References: ADR-001; SPEC-001 §3.1.
 *
 * @api
 */
final class ClassMetadata
{
    /**
     * @param class-string<\KaririCode\ORM\Contract\Entity> $class
     * @param list<ColumnMetadata>        $columns
     * @param list<RelationMetadata>      $relations
     * @param list<EmbeddedMetadata>      $embedded
     * @param array<string, list<string>> $lifecycleCallbacks  method names keyed by event
     */
    public function __construct(
        public readonly string               $class,
        public readonly string               $table,
        public readonly string               $schema,
        public readonly bool                 $rlsEnabled,
        public readonly bool                 $readOnly,
        public readonly ColumnMetadata       $idColumn,
        public readonly array                $columns,
        public readonly array                $relations,
        public readonly array                $embedded,
        public readonly array                $lifecycleCallbacks,
        public readonly ?DiscriminatorMetadata $discriminator  = null,
        // ── V4.1 fields ──────────────────────────────────────────────────────
        /** Column name for soft-delete timestamp (null = hard delete). */
        public readonly ?string              $softDeleteColumn = null,
        /** PHP property name carrying #[Version] (null = no optimistic lock). */
        public readonly ?string              $versionProperty  = null,
        /** Column name for version (null = no optimistic lock). */
        public readonly ?string              $versionColumn    = null,
        /** Cache region from #[Cacheable] (null = no second-level cache). */
        public readonly ?string              $cacheRegion      = null,
        /** Cache TTL in seconds from #[Cacheable(ttl)] (0 = no expiry, null = the region's). */
        public readonly ?int                 $cacheTtl         = null,
        // ── V4.4 fields ──────────────────────────────────────────────────────
        /**
         * Non-empty when the entity uses a composite primary key (#[CompositeId]).
         * When non-empty, $idColumn holds the first column and this list holds ALL
         * composite columns in declaration order.
         *
         * @var list<ColumnMetadata>
         */
        public readonly array                $compositeIdColumns = [],
        // ── V4.3 fields ──────────────────────────────────────────────────────
        /**
         * PHP property names of relations to cascade soft-delete.
         * Populated from #[SoftDeletable(cascade: [...])] (ADR-010).
         *
         * @var list<string>
         */
        public readonly array                $softDeleteCascade = [],
        /**
         * Auditable attribute instance when #[Auditable] is present, null otherwise.
         * Used by UnitOfWork to build audit-log inserts on every UPDATE.
         */
        public readonly ?\KaririCode\ORM\Attribute\Auditable $auditable = null,
        /**
         * The #[Index] declarations, names resolved.
         *
         * @var list<IndexMetadata>
         */
        public readonly array                $indexes = [],
        /**
         * The columns of every embedded object, "{prefix}{property}" with the
         * inferred type, nullable when the object or the property is.
         *
         * @var list<ColumnMetadata>
         */
        public readonly array                $embeddedColumns = [],
        /**
         * The root of the single-table hierarchy this class is a subclass of;
         * null for the root itself and for an entity outside one.
         *
         * @var class-string|null
         */
        public readonly ?string              $inheritanceRoot = null,
        public readonly bool $throughConstructor = false,
    ) {}

    /**
     * The class the IdentityMap keys this entity under: the root of its
     * single-table hierarchy, so a row has one instance whichever class finds it.
     *
     * @return class-string
     */
    public function identityClass(): string
    {
        return $this->inheritanceRoot ?? $this->class;
    }

    /**
     * The condition a query for a class of a single-table hierarchy adds:
     * `{column} IN (...)` over the values of the class and its subclasses,
     * the root's included, as Doctrine selects them, so a row of a kind the
     * map lacks is never read. Null outside a hierarchy; $prefix qualifies
     * the column ('t.').
     */
    public function discriminatorCondition(string $prefix = ''): ?SqlFragment
    {
        if ($this->discriminator === null) {
            return null;
        }

        $values = $this->discriminator->valuesFor($this->class);
        if ($values === []) {
            // An abstract class without mapped subclasses has no rows
            return SqlFragment::of('1 = 0');
        }
        $names = array_map(static fn(int $i): string => "__disc_{$i}", array_keys($values));

        return SqlFragment::of(
            "{$prefix}{$this->discriminator->column} IN (" . implode(', ', array_map(static fn(string $name): string => ":{$name}", $names)) . ')',
            array_combine($names, $values),
        );
    }

    /**
     * Whether every row this class selects is of this very class, so a lazy
     * ghost can stand for one before it is read: true outside a single-table
     * hierarchy and for a class of one without mapped subclasses.
     */
    public function isLeaf(): bool
    {
        if ($this->discriminator === null) {
            return true;
        }
        $own = $this->discriminator->resolveValue($this->class);

        return $own !== null && $this->discriminator->valuesFor($this->class) === [$own];
    }

    // ── Derived helpers ──────────────────────────────────────────────────

    public function qualifiedTable(): string
    {
        return $this->schema === 'public'
            ? $this->table
            : "{$this->schema}.{$this->table}";
    }

    /**
     * The sequence a sequence id is taken from: the #[Id] sequenceName, or
     * {table}_{column}_seq (PostgreSQL's name for a serial column), with the
     * schema unless it is 'public'.
     */
    public function idSequence(): string
    {
        $name = $this->idColumn->sequenceName ?? "{$this->table}_{$this->idColumn->columnName}_seq";

        return $this->schema === 'public' || str_contains($name, '.') ? $name : "{$this->schema}.{$name}";
    }

    public function columnForProperty(string $property): ?ColumnMetadata
    {
        if ($this->idColumn->propertyName === $property) {
            return $this->idColumn;
        }
        foreach ($this->columns as $col) {
            if ($col->propertyName === $property) {
                return $col;
            }
        }
        return null;
    }

    /**
     * Reverse of columnForProperty — returns the PHP property name for a DB column name.
     * Required by RelationLoader::loadBelongsTo to resolve FK columns to properties correctly
     * without relying on naive snake_case convention (SPEC-001 §3.1).
     */
    public function propertyForColumn(string $columnName): ?string
    {
        if ($this->idColumn->columnName === $columnName) {
            return $this->idColumn->propertyName;
        }
        foreach ($this->columns as $col) {
            if ($col->columnName === $columnName) {
                return $col->propertyName;
            }
        }
        return null;
    }

    /** @return list<ColumnMetadata> */
    public function insertableColumns(): array
    {
        $cols = [];

        if ($this->isCompositePk()) {
            // All composite PK columns are always assigned by application code
            foreach ($this->compositeIdColumns as $col) {
                if ($col->insertable) {
                    $cols[] = $col;
                }
            }
        } elseif ($this->idColumn->idStrategy !== 'identity') {
            // An assigned id comes from the application, a sequence id from persist()
            $cols[] = $this->idColumn;
        }

        foreach ($this->columns as $col) {
            if ($col->insertable && !$col->generated) {
                $cols[] = $col;
            }
        }
        return $cols;
    }

    /** @return list<ColumnMetadata> */
    public function updatableColumns(): array
    {
        return array_values(array_filter(
            $this->columns,
            static fn(ColumnMetadata $c): bool => $c->updatable && !$c->generated,
        ));
    }

    /** @return list<string> */
    public function callbacksFor(string $event): array
    {
        return $this->lifecycleCallbacks[$event] ?? [];
    }

    public function isSoftDeletable(): bool
    {
        return $this->softDeleteColumn !== null;
    }

    public function hasOptimisticLock(): bool
    {
        return $this->versionColumn !== null;
    }

    public function isCacheable(): bool
    {
        return $this->cacheRegion !== null;
    }

    public function isCompositePk(): bool
    {
        return $this->compositeIdColumns !== [];
    }

    /**
     * Returns all PK columns: the full composite list when isCompositePk(),
     * or a single-element list containing idColumn for simple PKs.
     *
     * @return list<ColumnMetadata>
     */
    public function allIdColumns(): array
    {
        return $this->isCompositePk()
            ? $this->compositeIdColumns
            : [$this->idColumn];
    }

    /**
     * Extracts the identity value for IdentityMap keying.
     * Returns a scalar for single-column PKs and a sorted assoc array for composite PKs.
     *
     * @param array<string, mixed> $row  DB row or hydrated property map keyed by column name
     * @return mixed the column value for a single-column PK (null before a DB-generated PK is assigned),
     *               or the key columns keyed by name for a composite PK
     */
    public function extractIdentity(array $row): mixed
    {
        if (!$this->isCompositePk()) {
            return $row[$this->idColumn->columnName] ?? null;
        }

        $names = array_map(static fn(ColumnMetadata $col): string => $col->columnName, $this->compositeIdColumns);

        return array_combine($names, array_map(static fn(string $name): mixed => $row[$name] ?? null, $names));
    }
}
