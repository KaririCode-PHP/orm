<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Schema;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Schema\SchemaComparator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// ── SchemaComparatorTest ─────────────────────────────────────────────

final class SchemaComparatorTest extends TestCase
{
    private MockObject&DatabaseConnection       $connection;
    private MetadataRegistry $metadata;
    private SchemaComparator               $manager;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(DatabaseConnection::class);
        $this->metadata   = new MetadataRegistry(new AttributeReader());
        $this->manager    = new SchemaComparator($this->connection, $this->metadata);
    }

    #[Test]
    public function diffReturnsNewTableDiffWhenTableDoesNotExist(): void
    {
        // information_schema returns empty → table is new
        $this->connection->method('fetchAll')->willReturn([]);

        $meta = $this->makeMeta();
        $diff = $this->manager->diffEntity($meta);

        self::assertTrue($diff->isNew);
        self::assertNotEmpty($diff->columnChanges);
        foreach ($diff->columnChanges as $change) {
            self::assertTrue($change->isAdd());
        }
    }

    #[Test]
    public function diffReturnsEmptyDiffWhenSchemaMatches(): void
    {
        // information_schema returns matching columns
        $this->connection->method('fetchAll')->willReturn([
            ['column_name' => 'id',   'data_type' => 'uuid',           'is_nullable' => 'NO'],
            ['column_name' => 'name', 'data_type' => 'character varying', 'is_nullable' => 'NO'],
        ]);

        $meta = $this->makeMeta();
        $diff = $this->manager->diffEntity($meta);

        self::assertFalse($diff->isNew);
        // No column changes because types match (equivalence mapping)
        self::assertEmpty(array_filter(
            $diff->columnChanges,
            fn($c) => $c->changeType !== 'modify',
        ));
    }

    #[Test]
    public function diffEmitsRlsPoliciesForNewRlsEnabledTable(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);

        $meta = $this->makeMeta(rlsEnabled: true);
        $diff = $this->manager->diffEntity($meta);

        self::assertTrue($diff->rlsEnabled);
        self::assertNotEmpty($diff->rlsPolicies);
        self::assertTrue(
            count(array_filter($diff->rlsPolicies, fn(string $p) => str_contains($p, 'ENABLE ROW LEVEL SECURITY'))) > 0,
        );
    }

    #[Test]
    public function diffAddsNewColumnWhenMissingFromLiveSchema(): void
    {
        // Only 'id' exists in DB — 'name' is new
        $this->connection->method('fetchAll')->willReturn([
            ['column_name' => 'id', 'data_type' => 'uuid', 'is_nullable' => 'NO'],
        ]);

        $meta = $this->makeMeta();
        $diff = $this->manager->diffEntity($meta);

        $addChanges = array_filter($diff->columnChanges, fn($c) => $c->isAdd());
        $colNames   = array_map(fn($c) => $c->columnName, array_values($addChanges));

        self::assertContains('name', $colNames);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function makeMeta(bool $rlsEnabled = false): ClassMetadata
    {
        return new ClassMetadata(
            class: \KaririCode\ORM\Contract\Entity::class,
            table: 'items',
            schema: 'public',
            rlsEnabled: $rlsEnabled,
            readOnly: false,
            idColumn: new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true, 'assigned'),
            columns: [
                new ColumnMetadata('name', 'name', 'string', false, true, true, false),
            ],
            relations: [],
            embedded: [],
            lifecycleCallbacks: [],
        );
    }
}
