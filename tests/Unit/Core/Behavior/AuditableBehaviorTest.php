<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Behavior;

use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Core\Behavior\AuditableBehavior;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AssignedKeyFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── AuditableBehaviorTest ────────────────────────────────────────────

final class AuditableBehaviorTest extends TestCase
{
    private ClassMetadata $meta;

    protected function setUp(): void
    {
        $this->meta = (new AttributeReader())->read(AssignedKeyFixture::class);
    }

    #[Test]
    public function noChangesWriteNoRow(): void
    {
        self::assertNull((new AuditableBehavior())->buildAuditInsert(
            attribute: new Auditable(),
            meta: $this->meta,
            entityId: 5,
            changeMap: [],
            actorId: 'user-1',
        ));
    }

    #[Test]
    public function theRowNamesTheEntityTheActorAndTheChanges(): void
    {
        $insert = (new AuditableBehavior())->buildAuditInsert(
            attribute: new Auditable(table: 'audit'),
            meta: $this->meta,
            entityId: 5,
            changeMap: ['name' => ['Ana', 'Conceição']],
            actorId: 'user-1',
        );

        self::assertNotNull($insert);
        self::assertSame(
            'INSERT INTO audit (entity_class, entity_id, actor_id, changes, created_at) VALUES (:audit_class, :audit_id, :audit_actor, :audit_changes, :audit_created_at)',
            $insert['sql'],
        );
        self::assertSame(['audit_class', 'audit_id', 'audit_actor', 'audit_changes', 'audit_created_at'], array_keys($insert['bindings']));
        self::assertSame(
            [AssignedKeyFixture::class, '5', 'user-1', '{"name":["Ana","Conceição"]}'],
            array_slice(array_values($insert['bindings']), 0, 4),
        );
        $createdAt = $insert['bindings']['audit_created_at'];
        self::assertIsString($createdAt);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $createdAt);
    }

    #[Test]
    public function withoutTheActorColumnNoActorIsBound(): void
    {
        $insert = (new AuditableBehavior())->buildAuditInsert(
            attribute: new Auditable(table: 'audit', withActor: false),
            meta: $this->meta,
            entityId: 5,
            changeMap: ['name' => ['a', 'b']],
            actorId: 'user-1',
        );

        self::assertNotNull($insert);
        self::assertSame(
            'INSERT INTO audit (entity_class, entity_id, changes, created_at) VALUES (:audit_class, :audit_id, :audit_changes, :audit_created_at)',
            $insert['sql'],
        );
        self::assertSame(['audit_class', 'audit_id', 'audit_changes', 'audit_created_at'], array_keys($insert['bindings']));
    }

    #[Test]
    public function aCompositeIdIsWrittenAsJsonAndAnUnknownOneAsEmpty(): void
    {
        $behavior = new AuditableBehavior();
        $changes  = ['name' => ['a', 'b']];

        $composite = $behavior->buildAuditInsert(
            attribute: new Auditable(),
            meta: $this->meta,
            entityId: ['order_id' => 9, 'code' => 'ção'],
            changeMap: $changes,
            actorId: null,
        );
        $unknown = $behavior->buildAuditInsert(
            attribute: new Auditable(),
            meta: $this->meta,
            entityId: null,
            changeMap: $changes,
            actorId: null,
        );

        self::assertSame('{"order_id":9,"code":"ção"}', $composite['bindings']['audit_id'] ?? null);
        self::assertSame('', $unknown['bindings']['audit_id'] ?? null);
    }

    #[Test]
    public function theTableDdlIsNamedAfterTheAttribute(): void
    {
        $ddl = (new AuditableBehavior())->createTableDdl('orders_audit');

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS orders_audit (', $ddl);
        self::assertStringContainsString('ON orders_audit (entity_class, entity_id)', $ddl);
        self::assertStringStartsWith('CREATE TABLE', $ddl);
        self::assertStringEndsWith('WHERE actor_id IS NOT NULL;', $ddl);
        self::assertSame(3, substr_count($ddl, ";\n") + 1);
    }

    #[Test]
    public function eachStatementStandsAloneAndIndexNamesDropTheSchema(): void
    {
        $statements = (new AuditableBehavior())->createTableStatements('audit.orders_log');

        self::assertCount(3, $statements);
        self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS audit.orders_log (', $statements[0]);
        self::assertSame('CREATE INDEX IF NOT EXISTS idx_audit_orders_log_entity ON audit.orders_log (entity_class, entity_id)', $statements[1]);
        self::assertSame('CREATE INDEX IF NOT EXISTS idx_audit_orders_log_actor ON audit.orders_log (actor_id) WHERE actor_id IS NOT NULL', $statements[2]);
        foreach ($statements as $statement) {
            self::assertStringNotContainsString(';', $statement);
        }
    }
}
