<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

// ── RemovalOrderTest ─────────────────────────────────────────────────

/** A flush deletes a row after those that refer to it, also when the reference was never read. */
#[CoversNothing]
final class RemovalOrderTest extends ForeignKeyTestCase
{
    #[Test]
    public function aDepotGoesAfterTheParcelThatRefersToIt(): void
    {
        $parcel = $this->found(ParcelFixture::class, 10);
        $depot  = $parcel->depot ?? self::fail('no depot');
        $this->session->remove($depot);
        $this->session->remove($parcel);
        $this->session->flush();

        self::assertSame([], $this->connection->fetchAll('SELECT id FROM parcels'));
        self::assertSame([], $this->connection->fetchAll('SELECT id FROM depots'));
    }

    #[Test]
    public function aNodeThatRefersToItselfIsDeleted(): void
    {
        $this->session->remove($this->found(NodeFixture::class, 3));
        $this->session->flush();

        self::assertNull($this->connection->fetchOne('SELECT id FROM nodes WHERE id = 3'));
    }

    /** @param list<int> $ids in the order of their removal */
    #[Test]
    #[DataProvider('pairs')]
    public function nodesThatReferToEachOtherAreDeleted(array $ids, bool $isRead): void
    {
        $this->connection->execute('PRAGMA foreign_keys = OFF');
        $this->connection->execute("INSERT INTO nodes VALUES (4, 5, 'left'), (5, 4, 'right')");
        $left  = $this->found(NodeFixture::class, 4);
        $right = $isRead ? $this->found(NodeFixture::class, 5) : $left->parent ?? self::fail('no parent');
        $nodes = [4 => $left, 5 => $right];
        foreach ($ids as $id) {
            $this->session->remove($nodes[$id]);
        }
        $this->session->flush();

        self::assertSame([], $this->connection->fetchAll('SELECT id FROM nodes WHERE id > 3'));
    }

    /** @return iterable<string, array{list<int>, bool}> */
    public static function pairs(): iterable
    {
        yield 'left first, both read' => [[4, 5], true];
        yield 'right first, both read' => [[5, 4], true];
        yield 'left first' => [[4, 5], false];
        yield 'right first' => [[5, 4], false];
    }
}
