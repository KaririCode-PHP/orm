<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Migration;

use KaririCode\ORM\Migration\MigrationGenerator;
use KaririCode\ORM\Schema\ColumnDiff;
use KaririCode\ORM\Schema\TableDiff;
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

    public function testGenerateWritesPhpFileWithUpAndDown(): void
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

    public function testGenerateEmitsRlsStatements(): void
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

    public function testGenerateThrowsForEmptyDiffs(): void
    {
        $this->expectException(\KaririCode\ORM\Exception\MigrationException::class);
        $this->expectExceptionCode(5296);
        (new MigrationGenerator())->generate([], $this->tmpDir);
    }

    public function testGeneratedFileContainsVersionMethod(): void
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
