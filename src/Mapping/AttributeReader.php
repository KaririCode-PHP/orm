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

// ── AttributeReader ──────────────────────────────────────────────────

/**
 * Reads PHP 8.4 Attributes from a class and produces immutable ClassMetadata.
 *
 * This is the sole source of mapping information — no XML, no YAML, no DSL.
 * Called once per entity class by MetadataRegistry; result is cached forever.
 *
 * V4.1: reads #[SoftDeletable], #[Version], and #[Cacheable] in addition
 * to the existing attribute set.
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

        $entityAttr     = $this->requireAttribute($ref, Entity::class, $class);
        if (!is_a($class, EntityContract::class, true)) {
            throw MappingException::notAnEntity($class);
        }
        $softDeleteAttr = $this->optionalClassAttribute($ref, SoftDeletable::class);
        $cacheAttr      = $this->optionalClassAttribute($ref, Cacheable::class);
        $auditableAttr  = $this->optionalClassAttribute($ref, Auditable::class);
        [$versionProp, $versionCol] = $this->readVersionColumn($ref);

        $compositeIdCols = $this->readCompositeIdColumns($ref);
        $idColumn        = $compositeIdCols !== []
            ? $compositeIdCols[0]
            : $this->readIdColumn($ref, $class);

        $columns = $this->readColumns($ref, $compositeIdCols);

        // Ensure the #[Version] property is hydrated and snapshotted. If the
        // developer did not also annotate it with #[Column], it would otherwise
        // be absent from $columns and never written from the DB row — leaving
        // the in-memory version at its default (0) and breaking optimistic
        // locking. Synthesize a non-updatable, non-insertable column so:
        //   - ReadonlyHydrator writes it from the DB row (hydrate uses columns)
        //   - SnapshotComparer ignores it (updatable: false)
        //   - executeInsert sets version = 0 via its manual path (insertable: false)
        if ($versionProp !== null && $versionCol !== null
            && !$this->columnsContain($columns, $versionCol)
        ) {
            $columns[] = new ColumnMetadata(
                propertyName: $versionProp,
                columnName: $versionCol,
                type: 'int',
                nullable: false,
                insertable: false,
                updatable: false,
                generated: false,
            );
        }

        return new ClassMetadata(
            class: $class,
            table: $entityAttr->table,
            schema: $entityAttr->schema,
            rlsEnabled: $entityAttr->rlsEnabled,
            readOnly: $entityAttr->readOnly,
            idColumn: $idColumn,
            columns: $columns,
            relations: $this->readRelations($ref),
            embedded: $this->readEmbedded($ref),
            lifecycleCallbacks: $this->readLifecycleCallbacks($ref),
            discriminator: $this->readDiscriminator($ref),
            softDeleteColumn: $softDeleteAttr?->column,
            versionProperty: $versionProp,
            versionColumn: $versionCol,
            cacheRegion: $cacheAttr?->region,
            cacheTtl: $cacheAttr->ttl ?? 0,
            softDeleteCascade: $softDeleteAttr->cascade ?? [],
            auditable: $auditableAttr,
            compositeIdColumns: $compositeIdCols,
        );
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
     * or [null, null] if no property carries #[Version].
     *
     * @return array{?string, ?string}
     * @param \ReflectionClass<object> $ref
     */
    private function readVersionColumn(\ReflectionClass $ref): array
    {
        foreach ($ref->getProperties() as $prop) {
            $attrs = $prop->getAttributes(Version::class);
            if ($attrs === []) {
                continue;
            }
            $versionAttr = $attrs[0]->newInstance();
            return [$prop->getName(), $versionAttr->column];
        }
        return [null, null];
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
     * @param list<ColumnMetadata> $compositeIdCols  already-processed composite PK cols to skip
     * @param \ReflectionClass<object> $ref
     * @return list<ColumnMetadata>
     */
    private function readColumns(\ReflectionClass $ref, array $compositeIdCols = []): array
    {
        $columns = [];
        $compositePropNames = array_map(
            static fn(ColumnMetadata $c) => $c->propertyName,
            $compositeIdCols,
        );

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
            if (in_array($prop->getName(), $compositePropNames, true)) {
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

            $relations[] = new RelationMetadata(
                propertyName: $prop->getName(),
                type: $rel->type,
                targetEntity: $rel->targetEntity,
                foreignKey: $rel->foreignKey !== '' ? $rel->foreignKey : $this->toSnakeCase($this->classBasename($rel->targetEntity)) . '_id',
                ownerKey: $rel->ownerKey,
                fetch: $rel->fetch,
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
        return strtolower((string) preg_replace('/[A-Z]/', '_$0', lcfirst($name)));
    }

    private function classBasename(string $class): string
    {
        $parts = explode('\\', $class);
        return end($parts);
    }
}
