<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Migration;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationGenerator;
use KaririCode\ORM\Core\Schema\ColumnDiff;
use KaririCode\ORM\Core\Schema\TableDiff;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NoteFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\FrozenClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── MigrationGeneratorTest ───────────────────────────────────────────

final class MigrationGeneratorTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/orm_migration_test_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tmpDir . '/*.php');
        array_map('unlink', $files === false ? [] : $files);
        rmdir($this->tmpDir);
    }

    #[Test]
    public function generateWritesPhpFileWithUpAndDown(): void
    {
        $diffs = [new TableDiff(
            tableName: 'public.orders',
            isNew: true,
            columnChanges: [
                new ColumnDiff('id', 'add', toType: 'UUID', toNullable: false),
                new ColumnDiff('name', 'add', toType: 'VARCHAR(255)', toNullable: false),
            ],
        )];

        $path = (new MigrationGenerator())->generate($diffs, $this->tmpDir);

        self::assertFileExists($path);

        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertStringContainsString('class Migration_', $content);
        self::assertStringContainsString('public function up(', $content);
        self::assertStringContainsString('public function down(', $content);
        self::assertStringContainsString('CREATE TABLE', $content);
        self::assertStringContainsString('DROP TABLE', $content);
    }

    #[Test]
    public function theGeneratedClassLoadsAsAMigrationAndRunsItsStatements(): void
    {
        $namespace = 'KaririCode\\ORM\\Tests\\Generated\\G' . bin2hex(random_bytes(4));
        $path      = (new MigrationGenerator())->generate(
            diffs: [new TableDiff(tableName: 'gen_orders', isNew: true, columnChanges: [
                new ColumnDiff('id', 'add', toType: 'INTEGER', toNullable: false),
                new ColumnDiff('note', 'add', toType: 'TEXT', toNullable: true),
            ])],
            directory: $this->tmpDir,
            namespace: $namespace,
        );

        require $path;
        $class     = $namespace . '\\' . basename($path, '.php');
        $migration = new $class();
        self::assertInstanceOf(Migration::class, $migration);

        $connection = Databases::sqlite();
        $migration->up($connection);
        self::assertSame([['name' => 'gen_orders']], $connection->fetchAll("SELECT name FROM sqlite_master WHERE name = 'gen_orders'"));
        self::assertSame(1, $connection->execute('INSERT INTO gen_orders (id, note) VALUES (1, NULL)'), 'note is nullable, id is not');

        $migration->down($connection);
        self::assertSame([], $connection->fetchAll("SELECT name FROM sqlite_master WHERE name = 'gen_orders'"));
    }

    #[Test]
    public function upAppliesEveryDiffInOrderAndDownUndoesItBackwards(): void
    {
        $namespace = 'KaririCode\\ORM\\Tests\\Generated\\G' . bin2hex(random_bytes(4));
        $path      = (new MigrationGenerator())->generate(
            diffs: [
                new TableDiff(tableName: 'a', isNew: true, columnChanges: [new ColumnDiff('id', 'add', toType: 'INTEGER', toNullable: false)], indexesToAdd: ['CREATE INDEX a_x ON a (id)', 'CREATE UNIQUE INDEX a_y ON a (id)']),
                new TableDiff(tableName: 'b', isNew: false, columnChanges: [new ColumnDiff('n', 'add', toType: 'TEXT', toNullable: true), new ColumnDiff('m', 'add', toType: 'INTEGER', toNullable: false)], indexesToAdd: ['CREATE INDEX b_n ON b (n)']),
            ],
            directory: $this->tmpDir . '/',
            namespace: $namespace,
        );
        self::assertSame($this->tmpDir . '/' . basename($path), $path, 'one separator, inside the directory');

        require $path;
        $class     = $namespace . '\\' . basename($path, '.php');
        $migration = new $class();
        self::assertInstanceOf(Migration::class, $migration);

        /** @var \ArrayObject<int, string> $executed */
        $executed   = new \ArrayObject();
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('execute')->willReturnCallback(static function (string $sql) use ($executed): int {
            $executed[] = $sql;

            return 0;
        });

        $migration->up($connection);
        self::assertSame([
            "CREATE TABLE a (\n    id INTEGER NOT NULL\n)",
            'CREATE INDEX a_x ON a (id)',
            'CREATE UNIQUE INDEX a_y ON a (id)',
            'ALTER TABLE b ADD COLUMN n TEXT',
            'ALTER TABLE b ADD COLUMN m INTEGER NOT NULL',
            'CREATE INDEX b_n ON b (n)',
        ], $executed->getArrayCopy());

        $executed->exchangeArray([]);
        $migration->down($connection);
        self::assertSame([
            'DROP INDEX IF EXISTS b_n',
            'ALTER TABLE b DROP COLUMN IF EXISTS m',
            'ALTER TABLE b DROP COLUMN IF EXISTS n',
            'DROP INDEX IF EXISTS a_y',
            'DROP INDEX IF EXISTS a_x',
            'DROP TABLE IF EXISTS a',
        ], $executed->getArrayCopy());
    }

    #[Test]
    public function anAuditTableHasTheColumnsAuditableBehaviorWrites(): void
    {
        $path    = (new MigrationGenerator())->generate(
            diffs: [],
            directory: $this->tmpDir,
            auditableEntities: [(new AttributeReader())->read(NoteFixture::class)],
        );
        $content = (string) file_get_contents($path);

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS note_audit (', $content);
        foreach (['entity_class', 'entity_id', 'actor_id', 'changes', 'created_at'] as $column) {
            self::assertMatchesRegularExpression("/^\\s+{$column}\\s/m", $content, $column);
        }
        self::assertSame(3, substr_count($content, 'CREATE '), 'the table and its two indexes, one statement each');
        self::assertStringContainsString('DROP TABLE IF EXISTS note_audit', $content);
    }

    #[Test]
    public function versionsCarryMicrosecondsAndAnExistingFileIsNeverOverwritten(): void
    {
        $diffs     = [new TableDiff(tableName: 'once', isNew: true, columnChanges: [new ColumnDiff('id', 'add', toType: 'INTEGER', toNullable: false)])];
        $generator = new MigrationGenerator(new FrozenClock('2026-12-06 21:00:00.123456'));

        $path = $generator->generate($diffs, $this->tmpDir);
        self::assertSame('Migration_20261206_210000_123456.php', basename($path));
        self::assertStringContainsString("return '20261206_210000_123456';", (string) file_get_contents($path));

        try {
            $generator->generate($diffs, $this->tmpDir);
            self::fail('a second file of the same version was written');
        } catch (MigrationException $e) {
            self::assertSame(5297, $e->getCode());
        }
    }

    #[Test]
    public function theDefaultClockGivesAUtcVersionOfMicrosecondPrecision(): void
    {
        $path = (new MigrationGenerator())->generate([new TableDiff(tableName: 'now', isNew: true, columnChanges: [new ColumnDiff('id', 'add', toType: 'INTEGER', toNullable: false)])], $this->tmpDir);

        self::assertMatchesRegularExpression('/^Migration_\d{8}_\d{6}_\d{6}\.php$/', basename($path));
    }

    #[Test]
    public function generateEmitsRlsStatements(): void
    {
        $diffs = [new TableDiff(
            tableName: 'notify.notifications',
            isNew: true,
            columnChanges: [
                new ColumnDiff('id', 'add', toType: 'UUID', toNullable: false),
            ],
            rlsEnabled: true,
            rlsPolicies: [
                'ALTER TABLE notify.notifications ENABLE ROW LEVEL SECURITY',
                'CREATE POLICY notifications_tenant_isolation ON notify.notifications USING (tenant_id::text = current_setting(\'app.current_tenant\', true))',
            ],
        )];

        $path    = (new MigrationGenerator())->generate($diffs, $this->tmpDir);
        $content = file_get_contents($path);
        self::assertIsString($content);

        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $content);
        self::assertStringContainsString('CREATE POLICY', $content);
    }

    #[Test]
    public function generateThrowsForEmptyDiffs(): void
    {
        $this->expectException(\KaririCode\ORM\Exception\MigrationException::class);
        $this->expectExceptionCode(5296);
        (new MigrationGenerator())->generate([], $this->tmpDir);
    }

    #[Test]
    public function generatedFileContainsVersionMethod(): void
    {
        $diffs = [new TableDiff(
            tableName: 'users',
            isNew: true,
            columnChanges: [
                new ColumnDiff('id', 'add', toType: 'UUID', toNullable: false),
            ],
        )];

        $path    = (new MigrationGenerator())->generate($diffs, $this->tmpDir);
        $content = file_get_contents($path);
        self::assertIsString($content);

        self::assertStringContainsString('public function version()', $content);
        self::assertStringContainsString('public function description()', $content);
    }
}
