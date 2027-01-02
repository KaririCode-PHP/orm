<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── EntityReadByAnotherSessionTest ───────────────────────────────────

/**
 * An entity that another session read has a row. A relation that cascades
 * persist took it for a new one and inserted a copy of it, whose id the
 * entity then had (SPEC-001 §8.4).
 */
#[CoversClass(UnitOfWork::class)]
final class EntityReadByAnotherSessionTest extends ForeignKeyTestCase
{
    private Session $other;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->other = SessionFactory::create($this->connection);
    }

    /** With a row that the session has read itself it was the same: the object is another. */
    #[Test]
    #[TestWith([false], 'whose row this session has not read')]
    #[TestWith([true], 'whose row this session has read')]
    public function aReferenceTakesItsIdAndInsertsNoCopy(bool $known): void
    {
        if ($known) {
            $this->found(ShelfFixture::class, 2);
        }
        $shelf         = $this->shelfOfTheOther(2);
        $volume        = new VolumeFixture('D');
        $volume->shelf = $shelf;
        $this->session->persist($volume);
        self::assertFalse($this->connection->inTransaction(), 'the look at the row leaves none open');
        $this->flushOnce();

        self::assertSame([[1, 2], 2, 2], [$this->ids('shelves'), $shelf->id, $this->row('volumes', $volume->id)['shelf_id']]);
        self::assertSame(EntityState::Detached, $this->session->stateOf($shelf), 'it stays with the session that read it');
    }

    /** The database is asked once for the row, not by each flush that finds the reference. */
    #[Test]
    public function itsRowIsLookedUpOnce(): void
    {
        $volume        = new VolumeFixture('D');
        $volume->shelf = $this->shelfOfTheOther(2);
        $this->session->persist($volume);
        $this->session->flush();
        $this->queries->reset();
        $this->session->flush();

        self::assertSame([], $this->queries->all());
    }

    #[Test]
    public function aCollectionThatGainsItGivesItsKeyToItsRow(): void
    {
        $volume = $this->volumeOfTheOther(10);
        $shelf  = $this->found(ShelfFixture::class, 2);
        $shelf->volumes = [...$shelf->volumes, $volume];
        $this->flushOnce();

        self::assertSame([10, 20, 30], $this->ids('volumes'));
        self::assertSame(['id' => 10, 'shelf_id' => 2, 'reader_id' => null, 'version' => 4, 'title' => 'A'], $this->row('volumes', 10));
        self::assertSame($volume, $this->session->getRepository(VolumeFixture::class)->find(10), 'one row, one object');
    }

    /** What a reference held first is found by a collection later. */
    #[Test]
    public function soDoesACollectionThatGainsWhatAReferenceHeld(): void
    {
        $leaf = $this->other->getRepository(NodeFixture::class)->find(2);
        self::assertInstanceOf(NodeFixture::class, $leaf);
        $twig         = new NodeFixture('twig');
        $twig->parent = $leaf;
        $this->session->persist($twig);
        $this->flushOnce();
        $this->found(GroveFixture::class, 3)->nodes = [$leaf];
        $this->flushOnce();

        self::assertSame([1, 2, 3, 4], $this->ids('nodes'));
        self::assertSame([2, 3], [$this->row('nodes', 4)['parent_id'], $this->row('nodes', 2)['parent_id']]);
    }

    /** What changed in it is for the other session to write. */
    #[Test]
    public function onlyTheKeyIsWrittenToIt(): void
    {
        $volume        = $this->volumeOfTheOther(10);
        $volume->title = 'A, annotated';
        $shelf         = $this->found(ShelfFixture::class, 2);
        $shelf->volumes = [...$shelf->volumes, $volume];
        $this->flushOnce();

        self::assertSame([2, 'A'], [$this->row('volumes', 10)['shelf_id'], $this->row('volumes', 10)['title']]);
    }

    /** An id alone is no row: the application may have set it, or a flush that was rolled back. */
    #[Test]
    public function oneWithAnIdThatNoRowHasIsInserted(): void
    {
        $shelf         = self::shelfWithId(77);
        $volume        = new VolumeFixture('D');
        $volume->shelf = $shelf;
        $this->session->persist($volume);
        $this->flushOnce();

        self::assertSame([[1, 2, 3], 3, 3], [$this->ids('shelves'), $shelf->id, $this->row('volumes', $volume->id)['shelf_id']]);
    }

    #[Test]
    public function oneThatAFailedFlushLeftWithAnIdIsInserted(): void
    {
        $shelf = new ShelfFixture('west');
        $this->session->persist($shelf);
        $this->session->persist(new CartFixture('refused'));
        try {
            $this->session->flush();
            self::fail('the cart was inserted');
        } catch (QueryException) {
        }
        self::assertSame([3, [1, 2]], [$shelf->id, $this->ids('shelves')], 'the id stays in the object, and the row does not');
        $volume        = new VolumeFixture('D');
        $volume->shelf = $shelf;
        $this->session->persist($volume);
        $this->flushOnce();

        self::assertSame([[1, 2, 3], 3], [$this->ids('shelves'), $this->row('volumes', $volume->id)['shelf_id']]);
    }

    private static function shelfWithId(int $id): ShelfFixture
    {
        $shelf     = new ShelfFixture('west');
        $shelf->id = $id;

        return $shelf;
    }

    private function shelfOfTheOther(int $id): ShelfFixture
    {
        $shelf = $this->other->getRepository(ShelfFixture::class)->find($id);
        self::assertInstanceOf(ShelfFixture::class, $shelf);

        return $shelf;
    }

    private function volumeOfTheOther(int $id): VolumeFixture
    {
        $volume = $this->other->getRepository(VolumeFixture::class)->find($id);
        self::assertInstanceOf(VolumeFixture::class, $volume);

        return $volume;
    }
}
