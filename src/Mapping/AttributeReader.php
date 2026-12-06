<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Attribute\Cacheable;
use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\CompositeId;
use KaririCode\ORM\Attribute\Discriminator;
use KaririCode\ORM\Attribute\Embedded;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Attribute\Index;
use KaririCode\ORM\Attribute\PostLoad;
use KaririCode\ORM\Attribute\PostPersist;
use KaririCode\ORM\Attribute\PostRemove;
use KaririCode\ORM\Attribute\PostUpdate;
use KaririCode\ORM\Attribute\PrePersist;
use KaririCode\ORM\Attribute\PreRemove;
use KaririCode\ORM\Attribute\PreUpdate;
use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Attribute\SoftDeletable;
use KaririCode\ORM\Attribute\Version;
use KaririCode\ORM\Contract\Entity as EntityContract;
use KaririCode\ORM\Exception\MappingException;
use KaririCode\ORM\Relation\RelationLoadMode;

// ── AttributeReader ──────────────────────────────────────────────────

/**
 * Builds the ClassMetadata of an entity class from its attributes: the only
 * mapping source (no XML, YAML or DSL).
 *
 * It reads #[Entity], the id (#[Id] or #[CompositeId]), #[Column],
 * #[Embedded], #[Relation], #[Version], #[SoftDeletable], #[Cacheable],
 * #[Auditable], #[Discriminator] and the lifecycle callback attributes on
 * public methods. Column names default to the property name in snake_case
 * and types to PropertyTypeResolver's inference; a #[Version] property gets
 * a synthesized column when it has no #[Column]. #[Index] is not read.
 *
 * Preconditions: the class carries #[Entity], implements Contract\Entity and
 * has one #[Id] or several #[CompositeId] (MappingException 5201, 5210,
 * 5202, 5203 otherwise).
 *
 * Thread-safety: stateless; MetadataRegistry caches what it returns.
 *
 * Side effects: none; reflection only.
 *
 * Example: `$meta = (new AttributeReader())->read(Order::class);`
 *
 * References: ADR-001; SPEC-001 §3.1.
 */
final class AttributeReader
{
    public function __construct(
        private readonly PropertyTypeResolver $typeResolver = new PropertyTypeResolver(),
    ) {}

    private const LIFECYCLE_ATTRS = [
        'prePersist'  => PrePersist::class,
        'postPersist' => PostPersist::class,
        'preUpdate'   => PreUpdate::class,
        'postUpdate'  => PostUpdate::class,
        'preRemove'   => PreRemove::class,
        'postRemove'  => PostRemove::class,
        'postLoad'    => PostLoad::class,
    ];

    /** @param class-string $class */
    public function read(string $class): ClassMetadata
    {
        $ref = new \ReflectionClass($class);

        $entityAttr     = $this->requireAttribute(ref: $ref, attrClass: Entity::class, entityClass: $class);
        if (!is_a(object_or_class: $class, class: EntityContract::class, allow_string: true)) {
            throw MappingException::notAnEntity($class);
        }
        $softDeleteAttr = $this->optionalClassAttribute($ref, SoftDeletable::class);
        $cacheAttr      = $this->optionalClassAttribute($ref, Cacheable::class);
        if ($cacheAttr !== null && $entityAttr->rlsEnabled) {
            // The cache is keyed by class and id; a tenant-scoped row depends on the tenant
            throw MappingException::cacheableTenantScoped($class);
        }
        $auditableAttr  = $this->optionalClassAttribute($ref, Auditable::class);
        $version        = $this->readVersionColumn($ref);

        $compositeIdCols = $this->readCompositeIdColumns($ref);
        $idColumn        = $compositeIdCols !== []
            ? $compositeIdCols[0]
            : $this->readIdColumn($ref, $class);

        $columns = $this->readColumns($ref);

        // Ensure the #[Version] property is hydrated and snapshotted. If the
        // developer did not also annotate it with #[Column], it would otherwise
        // be absent from $columns and never written from the DB row — leaving
        // the in-memory version at its default (0) and breaking optimistic
        // locking. Synthesize a non-updatable, non-insertable column so:
        //   - ReadonlyHydrator writes it from the DB row (hydrate uses columns)
        //   - SnapshotComparer ignores it (updatable: false)
        //   - executeInsert sets version = 0 via its manual path (insertable: false)
        if ($version !== null && !$this->columnsContain($columns, $version[1])) {
            $columns[] = new ColumnMetadata(
                propertyName: $version[0],
                columnName: $version[1],
                type: 'int',
                nullable: false,
                insertable: false,
                updatable: false,
                generated: false,
            );
        }

        $embedded        = $this->readEmbedded($ref);
        $embeddedColumns = array_merge(...array_map(
            fn(EmbeddedMetadata $e): array => $this->embeddedColumns(class: $e->class, prefix: $e->prefix, nullable: $e->nullable),
            $embedded,
        ));

        return new ClassMetadata(
            class: $class,
            table: $entityAttr->table,
            schema: $entityAttr->schema,
            rlsEnabled: $entityAttr->rlsEnabled,
            readOnly: $entityAttr->readOnly,
            idColumn: $idColumn,
            columns: $columns,
            relations: $this->readRelations($ref),
            embedded: $embedded,
            lifecycleCallbacks: $this->readLifecycleCallbacks($ref),
            discriminator: $this->readDiscriminator($ref),
            softDeleteColumn: $softDeleteAttr?->column,
            versionProperty: $version[0] ?? null,
            versionColumn: $version[1] ?? null,
            cacheRegion: $cacheAttr?->region,
            cacheTtl: $cacheAttr?->ttl,
            softDeleteCascade: $softDeleteAttr->cascade ?? [],
            auditable: $auditableAttr,
            compositeIdColumns: $compositeIdCols,
            indexes: $this->readIndexes(ref: $ref, table: $entityAttr->table, mapped: [$idColumn, ...$compositeIdCols, ...$columns, ...$embeddedColumns]),
            embeddedColumns: $embeddedColumns,
        );
    }

    /**
     * The #[Index] declarations, each column checked against the mapped ones
     * (the soft-delete and version columns and the embedded ones included).
     *
     * @param \ReflectionClass<object> $ref
     * @param list<ColumnMetadata>     $mapped
     * @return list<IndexMetadata>
     */
    private function readIndexes(\ReflectionClass $ref, string $table, array $mapped): array
    {
        $known = array_map(static fn(ColumnMetadata $c): string => $c->columnName, $mapped);
        $softDelete = $this->optionalClassAttribute($ref, SoftDeletable::class);
        if ($softDelete !== null) {
            $known[] = $softDelete->column;
        }

        $indexes = [];
        foreach ($ref->getAttributes(Index::class) as $attribute) {
            $index = $attribute->newInstance();
            foreach ($index->columns as $column) {
                if (!in_array(needle: $column, haystack: $known, strict: true)) {
                    throw MappingException::unknownIndexColumn(class: $ref->getName(), column: $column);
                }
            }
            $indexes[] = new IndexMetadata(
                name: $index->name ?? IndexMetadata::named(table: $table, columns: $index->columns, unique: $index->unique),
                columns: $index->columns,
                unique: $index->unique,
                type: $index->type,
            );
        }

        return $indexes;
    }

    /** @param list<ColumnMetadata> $columns */
    private function columnsContain(array $columns, string $columnName): bool
    {
        foreach ($columns as $col) {
            if ($col->columnName === $columnName) {
                return true;
            }
        }
        return false;
    }

    // ── Private helpers ──────────────────────────────────────────────────

    /**
     * @template T of object
     * @param class-string<T> $attrClass
     * @return T
     * @param \ReflectionClass<object> $ref
     */
    private function requireAttribute(\ReflectionClass $ref, string $attrClass, string $entityClass): object
    {
        $attrs = $ref->getAttributes($attrClass);
        if ($attrs === []) {
            throw MappingException::missingEntityAttribute($entityClass);
        }
        return $attrs[0]->newInstance();
    }

    /**
     * @template T of object
     * @param class-string<T> $attrClass
     * @return T|null
     * @param \ReflectionClass<object> $ref
     */
    private function optionalClassAttribute(\ReflectionClass $ref, string $attrClass): ?object
    {
        $attrs = $ref->getAttributes($attrClass);
        return $attrs !== [] ? $attrs[0]->newInstance() : null;
    }

    /**
     * Returns [phpPropertyName, columnName] for the #[Version]-annotated property,
     * or null if no property carries #[Version].
     *
     * @return array{string, string}|null
     * @param \ReflectionClass<object> $ref
     */
    private function readVersionColumn(\ReflectionClass $ref): ?array
    {
        foreach ($ref->getProperties() as $prop) {
            $attrs = $prop->getAttributes(Version::class);
            if ($attrs === []) {
                continue;
            }
            $versionAttr = $attrs[0]->newInstance();
            return [$prop->getName(), $versionAttr->column];
        }
        return null;
    }

    /**
     * @param \ReflectionClass<object> $ref
     */
    private function readIdColumn(\ReflectionClass $ref, string $class): ColumnMetadata
    {
        $idColumns = [];

        foreach ($ref->getProperties() as $prop) {
            $idAttrs = $prop->getAttributes(Id::class);
            if ($idAttrs === []) {
                continue;
            }

            $idAttr  = $idAttrs[0]->newInstance();
            $colAttr = $this->columnAttrFor($prop);
            self::checkIdStrategy(idAttr: $idAttr, class: $class);

            $idColumns[] = new ColumnMetadata(
                propertyName: $prop->getName(),
                columnName: $colAttr->name ?? $this->toSnakeCase($prop->getName()),
                type: $colAttr->type ?? $this->typeResolver->resolve($prop),
                nullable: false,
                insertable: true,
                updatable: false,
                generated: $idAttr->strategy === 'identity',
                isId: true,
                idStrategy: $idAttr->strategy,
                sequenceName: $idAttr->sequenceName,
                allocationSize: $idAttr->allocationSize,
            );
        }

        if (count($idColumns) === 0) {
            throw MappingException::missingIdProperty($class);
        }
        // Guard: if > 1 #[Id] found, developer should use #[CompositeId] instead
        if (count($idColumns) > 1) {
            throw MappingException::ambiguousId($class);
        }

        return $idColumns[0];
    }

    /** A strategy outside Id's three and an allocation size below 1 are refused here, not at the first INSERT. */
    private static function checkIdStrategy(Id $idAttr, string $class): void
    {
        if (!in_array(needle: $idAttr->strategy, haystack: [Id::ASSIGNED, Id::IDENTITY, Id::SEQUENCE], strict: true)) {
            throw MappingException::unknownIdStrategy($class);
        }

        if ($idAttr->allocationSize < 1) {
            throw MappingException::invalidAllocationSize($class);
        }
    }

    /**
     * Reads all #[CompositeId]-annotated properties in declaration order.
     * Returns an empty list for entities with a single #[Id].
     *
     * @return list<ColumnMetadata>
     * @param \ReflectionClass<object> $ref
     */
    private function readCompositeIdColumns(\ReflectionClass $ref): array
    {
        $cols = [];

        foreach ($ref->getProperties() as $prop) {
            $attrs = $prop->getAttributes(CompositeId::class);
            if ($attrs === []) {
                continue;
            }

            $attr  = $attrs[0]->newInstance();
            $cols[] = new ColumnMetadata(
                propertyName: $prop->getName(),
                columnName: $attr->name ?? $this->toSnakeCase($prop->getName()),
                type: $attr->type,
                nullable: $attr->nullable,
                insertable: $attr->insertable,
                updatable: false,  // PK columns are never updatable
                generated: false,
                isId: true,
                idStrategy: 'assigned',
            );
        }

        return $cols;
    }

    /**
     * The #[Column] properties; #[Id], #[CompositeId], #[Relation] and
     * #[Embedded] properties are read by their own readers.
     *
     * @param \ReflectionClass<object> $ref
     * @return list<ColumnMetadata>
     */
    private function readColumns(\ReflectionClass $ref): array
    {
        $columns = [];

        foreach ($ref->getProperties() as $prop) {
            if ($prop->getAttributes(Id::class)          !== []) {
                continue;
            }
            if ($prop->getAttributes(CompositeId::class) !== []) {
                continue;
            }
            if ($prop->getAttributes(Relation::class)    !== []) {
                continue;
            }
            if ($prop->getAttributes(Embedded::class)    !== []) {
                continue;
            }

            $colAttrs = $prop->getAttributes(Column::class);
            if ($colAttrs === []) {
                continue;
            }

            $col = $colAttrs[0]->newInstance();

            $columns[] = new ColumnMetadata(
                propertyName: $prop->getName(),
                columnName: $col->name ?? $this->toSnakeCase($prop->getName()),
                type: $col->type ?? $this->typeResolver->resolve($prop),
                nullable: $col->nullable,
                insertable: $col->insertable,
                updatable: $col->updatable,
                generated: $col->generated,
                comparator: $col->comparator,
            );
        }

        return $columns;
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @return list<RelationMetadata>
     */
    private function readRelations(\ReflectionClass $ref): array
    {
        $relations = [];

        foreach ($ref->getProperties() as $prop) {
            $relAttrs = $prop->getAttributes(Relation::class);
            if ($relAttrs === []) {
                continue;
            }

            $rel = $relAttrs[0]->newInstance();
            if (array_diff($rel->cascade, ['persist', 'remove']) !== [] || ($rel->polymorphic && ($rel->morphType ?? '') === '')) {
                throw MappingException::invalidRelationOption(class: $ref->getName(), property: $prop->getName());
            }

            $relations[] = new RelationMetadata(
                propertyName: $prop->getName(),
                type: $rel->type,
                targetEntity: $rel->targetEntity,
                foreignKey: $rel->foreignKey !== '' ? $rel->foreignKey : $this->toSnakeCase($this->classBasename($rel->targetEntity)) . '_id',
                ownerKey: $rel->ownerKey,
                fetch: $rel->fetch instanceof RelationLoadMode
                    ? $rel->fetch
                    : RelationLoadMode::tryFrom($rel->fetch) ?? throw MappingException::invalidRelationOption(class: $ref->getName(), property: $prop->getName()),
                cascade: $rel->cascade,
                pivotTable: $rel->pivotTable,
                pivotForeignKey: $rel->pivotForeignKey,
                pivotRelatedKey: $rel->pivotRelatedKey,
                polymorphic: $rel->polymorphic,
                morphType: $rel->morphType,
                morphClass: $rel->morphClass,
            );
        }

        return $relations;
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @return list<EmbeddedMetadata>
     */
    private function readEmbedded(\ReflectionClass $ref): array
    {
        $embedded = [];

        foreach ($ref->getProperties() as $prop) {
            $embAttrs = $prop->getAttributes(Embedded::class);
            if ($embAttrs === []) {
                continue;
            }

            $emb = $embAttrs[0]->newInstance();

            $embedded[] = new EmbeddedMetadata(
                propertyName: $prop->getName(),
                class: $emb->class,
                prefix: $emb->prefix,
                nullable: $emb->nullable,
            );
        }

        return $embedded;
    }

    /**
     * The columns of an embedded class: one per stored property, typed like a
     * #[Column] without type:, nullable when the object or the property is.
     *
     * @param class-string $class
     * @return list<ColumnMetadata>
     */
    private function embeddedColumns(string $class, string $prefix, bool $nullable): array
    {
        $columns = [];
        foreach ((new \ReflectionClass($class))->getProperties() as $prop) {
            if ($prop->isStatic() || $prop->isVirtual()) {
                continue;
            }
            $columns[] = new ColumnMetadata(
                propertyName: $prop->getName(),
                columnName: $prefix . $prop->getName(),
                type: $this->typeResolver->resolve($prop),
                nullable: $nullable || ($prop->getType()?->allowsNull() ?? true),
                insertable: true,
                updatable: true,
                generated: false,
            );
        }

        return $columns;
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @return array<string, list<string>>
     */
    private function readLifecycleCallbacks(\ReflectionClass $ref): array
    {
        $callbacks = [];

        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach (self::LIFECYCLE_ATTRS as $event => $attrClass) {
                if ($method->getAttributes($attrClass) !== []) {
                    $callbacks[$event][] = $method->getName();
                }
            }
        }

        return $callbacks;
    }

    /**
     * @param \ReflectionClass<object> $ref
     */
    private function readDiscriminator(\ReflectionClass $ref): ?DiscriminatorMetadata
    {
        $attrs = $ref->getAttributes(Discriminator::class);
        if ($attrs === []) {
            return null;
        }

        $disc = $attrs[0]->newInstance();

        return new DiscriminatorMetadata(
            column: $disc->column,
            map: $disc->map,
        );
    }

    private function columnAttrFor(\ReflectionProperty $prop): ?Column
    {
        $attrs = $prop->getAttributes(Column::class);
        return $attrs !== [] ? $attrs[0]->newInstance() : null;
    }

    private function toSnakeCase(string $name): string
    {
        return strtolower((string) preg_replace(pattern: '/[A-Z]/', replacement: '_$0', subject: lcfirst($name)));
    }

    private function classBasename(string $class): string
    {
        $parts = explode('\\', $class);
        return end($parts);
    }
}
