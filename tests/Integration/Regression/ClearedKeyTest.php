<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── ClearedKeyTest ───────────────────────────────────────────────────

/**
 * With ON DELETE SET NULL the database clears a key as it deletes the row
 * that the key named, and the object goes on holding it. When what gives the
 * key next has the same id, nothing changes in the object, and the row has to
 * be given the key all the same.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(UnitOfWork::class)]
final class ClearedKeyTest extends ForeignKeyTestCase
{
    private ShelfFixture $shelf;

    private VolumeFixture $volume;

    /** Shelf 2 has the highest id, which SQLite gives again once the row is gone. */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->volume = $this->found(VolumeFixture::class, 30);
        $this->shelf  = $this->found(ShelfFixture::class, 2);
        self::assertSame($this->shelf, $this->volume->shelf);
    }

    #[Test]
    #[TestWith(['reference'])]
    #[TestWith(['collection'])]
    public function aShelfThatComesBackWithItsIdHasItsVolumeAgain(string $side): void
    {
        if ($side === 'collection') {
            $this->leaveOnlyTheKey();
            self::assertSame([$this->volume], [...$this->shelf->volumes]);
        }
        $this->removeTheShelf();
        $this->session->persist($this->shelf);
        $this->flushOnce();

        $this->assertInTheShelfWithId2($this->shelf);
    }

    /** @return iterable<string, array{string, bool, bool}> the side that gains it, whether it is another shelf, and whether that had the id for a flush already */
    public static function gains(): iterable
    {
        foreach (['reference', 'collection'] as $side) {
            foreach (['the same shelf' => false, 'another shelf' => true] as $shelf => $another) {
                yield "a {$side}: {$shelf}, as it gets the id" => [$side, $another, false];
                yield "a {$side}: {$shelf}, later"             => [$side, $another, true];
            }
        }
    }

    #[Test]
    #[DataProvider('gains')]
    public function aShelfThatGetsTheIdHasTheVolumeThatItGains(string $side, bool $another, bool $later): void
    {
        $this->leaveOnlyTheKey();
        $this->removeTheShelf();
        $shelf = $another ? new ShelfFixture('west') : $this->shelf;
        $this->session->persist($shelf);
        if ($later) {
            $this->flushOnce();
            self::assertNull($this->key(), 'nobody gave the key again');
        }
        if ($side === 'reference') {
            $this->volume->shelf = $shelf;
        } else {
            $shelf->volumes = [$this->volume];
        }
        $this->flushOnce();

        $this->assertInTheShelfWithId2($shelf);
    }

    /** Between the two, the object had the key of another shelf, which no flush wrote. */
    #[Test]
    public function aKeyChangedByHandMeanwhileDoesNotHideIt(): void
    {
        $this->removeTheShelf();
        $this->volume->shelfId = 1;
        $shelf = new ShelfFixture('west');
        $shelf->volumes = [$this->volume];
        $this->session->persist($shelf);
        $this->flushOnce();

        $this->assertInTheShelfWithId2($shelf);
    }

    /** The application gave it, and gives it again. */
    #[Test]
    public function anIdOfTheApplicationIsTheSameAgainToo(): void
    {
        $this->connection->execute("INSERT INTO sponsors VALUES ('acme', 'Acme')");
        $this->connection->execute("UPDATE students SET sponsor_id = 'acme' WHERE id = 1");
        $student = $this->found(StudentFixture::class, 1);
        $sponsor = $student->sponsor;
        self::assertSame('Acme', $sponsor?->name);
        $this->session->remove($sponsor);
        $this->flushOnce();
        self::assertNull($this->row('students', 1)['sponsor_id']);

        $this->session->persist($sponsor);
        $this->flushOnce();
        self::assertSame(['acme', 'acme'], [$student->sponsorId, $this->row('students', 1)['sponsor_id']]);
    }

    /** Its row is newer than that of the shelf, so the database has cleared nothing: an UPDATE would only raise the version. */
    #[Test]
    public function aVolumeInsertedWithTheKeyIsNotGivenItAgain(): void
    {
        $this->session->remove($this->volume);
        $this->flushOnce();
        $shelf = new ShelfFixture('west');
        $this->session->persist($shelf);
        $this->flushOnce();
        $this->volume->shelfId = $shelf->id;
        $this->session->persist($this->volume);
        $this->flushOnce();
        $shelf->volumes = [$this->volume];
        $this->flushOnce();

        self::assertSame([3, 0], [$this->key(), $this->row('volumes', $this->volume->id)['version']]);
    }

    /** The volume has the key of the shelf, and neither refers to the other. */
    private function leaveOnlyTheKey(): void
    {
        $this->volume->shelf = null;
        $this->flushOnce();
        $this->volume->shelfId = 2;
        $this->flushOnce();
        self::assertSame(2, $this->key());
    }

    private function removeTheShelf(): void
    {
        $this->session->remove($this->shelf);
        $this->flushOnce();
        self::assertSame([null, 2], [$this->key(), $this->volume->shelfId], 'the database cleared it in the row alone');
    }

    private function assertInTheShelfWithId2(ShelfFixture $shelf): void
    {
        self::assertSame([2, 2, 2], [$shelf->id, $this->volume->shelfId, $this->key()]);
        self::assertSame($this->volume->version, $this->row('volumes', $this->volume->id)['version']);
    }

    /** The key of the volume in its row. */
    private function key(): mixed
    {
        return $this->row('volumes', $this->volume->id)['shelf_id'];
    }
}
