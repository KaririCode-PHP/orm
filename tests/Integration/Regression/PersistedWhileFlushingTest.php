<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Contract\FlushListener;
use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── PersistedWhileFlushingTest ───────────────────────────────────────

/**
 * A listener gives a volume another shelf while the flush that updates it
 * runs. The next flush inserts that shelf, so until then no key takes the id
 * that it holds: a default such as 0, or the id of its former row.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(IdHistory::class)]
final class PersistedWhileFlushingTest extends ForeignKeyTestCase
{
    private VolumeFixture $volume;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->volume = $this->found(VolumeFixture::class, 30);
    }

    /** @param 'collection'|'reference' $side */
    #[Test]
    #[TestWith(['collection'], 'by its collection')]
    #[TestWith(['reference'], 'by the reference')]
    public function aNewShelfGivesItsKeyWithTheNextFlush(string $side): void
    {
        $shelf = new ShelfFixture('west');
        $this->editWhile(function () use ($shelf, $side): void {
            $this->give($shelf, $side);
            $this->session->persist($shelf);
        });

        self::assertSame([3, 3], [$shelf->id, $this->shelfOfTheVolume()]);
    }

    /** @param 'collection'|'reference' $side */
    #[Test]
    #[TestWith(['collection'], 'by its collection')]
    #[TestWith(['reference'], 'by the reference')]
    public function soDoesARemovedOneThatComesBack(string $side): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        $this->session->remove($shelf);
        $this->flushOnce();
        $this->editWhile(function () use ($shelf, $side): void {
            $this->give($shelf, $side);
            $this->session->persist($shelf);
        });

        self::assertSame([3, 3], [$shelf->id, $this->shelfOfTheVolume()]);
    }

    /** The relation cascades, and the walk that finds it is the next one. */
    #[Test]
    public function soDoesOneThatNobodyPersisted(): void
    {
        $shelf = new ShelfFixture('west');
        $this->editWhile(fn() => $this->give($shelf, 'reference'));

        self::assertSame([3, 3], [$shelf->id, $this->shelfOfTheVolume()]);
    }

    /** A row may have the id 0, and then it is one. */
    #[Test]
    public function aShelfWithTheIdZeroGivesIt(): void
    {
        $this->connection->execute("INSERT INTO shelves VALUES (0, 'lost and found')");
        $this->volume->shelf = $this->found(ShelfFixture::class, 0);
        $this->flushOnce();

        self::assertSame(0, $this->shelfOfTheVolume());
    }

    /** @param 'collection'|'reference' $side */
    private function give(ShelfFixture $shelf, string $side): void
    {
        if ($side === 'collection') {
            $shelf->volumes = [$this->volume];
        } else {
            $this->volume->shelf = $shelf;
        }
    }

    /** A flush that writes the title, and has $do called before its first statement; then the next one. */
    private function editWhile(\Closure $do): void
    {
        $listener = new class ($do) implements FlushListener {
            /** @param \Closure(): void $do */
            public function __construct(private readonly \Closure $do) {}

            #[\Override]
            public function preFlush(array $changes): void
            {
                ($this->do)();
            }

            #[\Override]
            public function postFlush(array $changes): void {}
        };
        $this->session->addFlushListener($listener);
        $this->volume->title = 'edited';
        $this->session->flush();
        $this->session->removeFlushListener($listener);
        self::assertSame([2, 'edited'], [$this->shelfOfTheVolume(), $this->row('volumes', 30)['title']], 'the key waits');

        $this->flushOnce();
    }

    private function shelfOfTheVolume(): mixed
    {
        return $this->row('volumes', 30)['shelf_id'];
    }
}
