<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

use KaririCode\ORM\Exception\ValueNotConvertibleException;
use KaririCode\ORM\Exception\SequenceNotSupportedException;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;

// ── SequenceGenerator ────────────────────────────────────────────────

/**
 * Gives #[Id(strategy: 'sequence')] entities their ids from the database
 * sequence, before the INSERT.
 *
 * assign() writes the next value into an entity whose id is unset or null
 * and leaves a set id alone. With allocationSize n, one nextval() reserves
 * n ids, handed out in order until the block is used up (the pooled
 * optimizer); the blocks live in this object.
 *
 * Preconditions: the sequence exists and, with allocationSize n > 1,
 * increments by n, or ids repeat; the database has sequences
 * (SequenceNotSupportedException otherwise; Oracle MySQL is rejected before NEXTVAL()).
 *
 * Thread-safety: keeps the reserved blocks per instance; one per unit of
 * work or bulk operator, never shared between processes.
 *
 * Side effects: advances the sequence (sequences are not transactional, so
 * a rolled-back flush leaves a gap) and writes the entity's id property.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Schema\Dialect\PostgreSqlDialect;
 * use KaririCode\ORM\Core\UnitOfWork\SequenceGenerator;
 *
 * #[Entity(table: 'invoices')]
 * final class Invoice implements EntityContract
 * {
 *     #[Id(strategy: 'sequence', allocationSize: 10)] public int $id;
 * }
 *
 * // SQLite has no sequences: nextval() is registered by hand to stand in for PostgreSQL's
 * $calls = 0;
 * $pdo = new Pdo\Sqlite('sqlite::memory:');
 * $pdo->createFunction('nextval', function (string $name) use (&$calls): int {
 *     return 100 + 10 * $calls++;
 * });
 * $sequences = new SequenceGenerator(new Connection(fn () => $pdo), new PostgreSqlDialect());
 * $metadata = (new AttributeReader())->read(Invoice::class);
 * [$first, $second] = [new Invoice(), new Invoice()];
 * $sequences->assign($metadata, $first);
 * $sequences->assign($metadata, $second);
 *
 * assert([$first->id, $second->id, $calls] === [100, 101, 1]);   // one call reserved ten ids
 * ```
 *
 * References: ADR-018; SPEC-001 §3.1, §4.1; Doctrine ORM 3.7, Basic
 * Mapping (sequence generator, allocationSize).
 *
 * @api
 */
final class SequenceGenerator
{
    private readonly Dialect $dialect;
    private ?bool $mariaDb = null;

    /** @var array<string, array{int, int}> next and last id of the block reserved per sequence */
    private array $blocks = [];

    public function __construct(
        private readonly DatabaseConnection $connection,
        ?Dialect $dialect = null,
    ) {
        $this->dialect = $dialect ?? DialectResolver::forDriver($connection->driverName());
    }

    /** A sequence-strategy entity without an id gets the next value; any other entity is left as it is. */
    public function assign(ClassMetadata $metadata, Entity $entity): void
    {
        if ($metadata->isCompositePk() || $metadata->idColumn->idStrategy !== 'sequence') {
            return;
        }

        $property = new \ReflectionProperty($entity, $metadata->idColumn->propertyName);
        if ($property->isInitialized($entity) && $property->getValue($entity) !== null) {
            return;
        }

        $property->setValue($entity, $this->next($metadata));
    }

    /** The next id of the entity's sequence, from the reserved block or a new one. */
    public function next(ClassMetadata $metadata): int
    {
        $sequence      = $metadata->idSequence();
        [$next, $last] = $this->blocks[$sequence] ?? $this->reserve(metadata: $metadata, sequence: $sequence);

        if ($next > $last) {
            [$next, $last] = $this->reserve(metadata: $metadata, sequence: $sequence);
        }

        $this->blocks[$sequence] = [$next + 1, $last];

        return $next;
    }

    // ── Private ──────────────────────────────────────────────────────────

    /** @return array{int, int} the first and last id of a new block */
    private function reserve(ClassMetadata $metadata, string $sequence): array
    {
        $first = $this->fetch(metadata: $metadata, sequence: $sequence);

        return [$first, $first + $metadata->idColumn->allocationSize - 1];
    }

    private function fetch(ClassMetadata $metadata, string $sequence): int
    {
        if ($this->connection->driverName() === 'mysql' && !$this->isMariaDb()) {
            throw SequenceNotSupportedException::byDriver(class: $metadata->class, driver: 'mysql');
        }
        $query = $this->dialect->nextSequenceValueSql($sequence)
            ?? throw SequenceNotSupportedException::byDriver(class: $metadata->class, driver: $this->dialect->driverName());

        $value = filter_var(
            ScalarValue::scalar($this->connection->fetchOne($query->sql, $query->bindings)['id'] ?? null, 'int'),
            FILTER_VALIDATE_INT,
        );

        return is_int($value) ? $value : throw ValueNotConvertibleException::byType('int');
    }

    private function isMariaDb(): bool
    {
        return $this->mariaDb ??= stripos(ScalarValue::string(
            $this->connection->fetchOne('SELECT VERSION() AS server_version')['server_version'] ?? null,
            'server_version',
        ), 'MariaDB') !== false;
    }
}
