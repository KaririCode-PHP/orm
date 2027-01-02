<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Exception\PropertyNotWritableException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

// ── ReadonlyKeyTest ──────────────────────────────────────────────────

/**
 * PHP writes a readonly property once, so a foreign key that is one cannot
 * follow a relation to another row. The flush ended in an Error of PHP
 * (ADR-005, SPEC-001 §8.4).
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(PropertyNotWritableException::class)]
#[Group('fail-closed')]
final class ReadonlyKeyTest extends ForeignKeyTestCase
{
    /** The first flush writes the key that one of them gives, and the next finds that the other names another row. */
    #[Test]
    public function twoRelationsThatNameDifferentRowsAreRefused(): void
    {
        $errand           = new ErrandFixture('errand');
        $errand->asked    = $this->found(NodeFixture::class, 1);
        $errand->answered = $this->found(NodeFixture::class, 2);
        $this->session->persist($errand);

        $this->assertRefused(ErrandFixture::class, 'parentId', function (): void {
            $this->session->flush();
            $this->session->flush();
        });
        self::assertSame(2, $this->row('nodes', $errand->id)['parent_id']);
    }

    #[Test]
    public function aReferenceToAnotherRowIsRefused(): void
    {
        $this->connection->execute("INSERT INTO depots VALUES (2, 'Juazeiro')");
        $this->found(ParcelFixture::class, 10)->depot = $this->found(DepotFixture::class, 2);

        $this->assertRefused(ParcelFixture::class, 'depotId', $this->session->flush(...));
        self::assertSame(1, $this->row('parcels', 10)['depot_id']);
    }

    #[Test]
    public function soIsACollectionThatGainsTheEntity(): void
    {
        $this->connection->execute("INSERT INTO depots VALUES (2, 'Juazeiro')");
        $this->found(DepotFixture::class, 2)->parcels = [$this->found(ParcelFixture::class, 10)];

        $this->assertRefused(ParcelFixture::class, 'depotId', $this->session->flush(...));
        self::assertSame(1, $this->row('parcels', 10)['depot_id']);
    }

    private function assertRefused(string $class, string $property, \Closure $flush): void
    {
        try {
            $flush();
            self::fail('the key was written');
        } catch (PropertyNotWritableException $refused) {
            self::assertSame([$class, $property], [$refused->class, $refused->property]);
            self::assertStringContainsString('foreign key', $refused->getMessage());
        }
    }
}
