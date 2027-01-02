<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AccountFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AccountNumber;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AssignedKeyFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\DefaultIdFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\GeneratedKeyFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\OrderLineFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\TextIdFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\TrashableFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── IdHistoryTest ────────────────────────────────────────────────────

/** Which id a key takes from an entity, and what is known of the rows that it had. */
#[CoversClass(IdHistory::class)]
final class IdHistoryTest extends TestCase
{
    private IdHistory $ids;

    private IdentityMap $identityMap;

    protected function setUp(): void
    {
        $types = new TypeRegistry();
        $types->register('account_number', new class implements TypeConverter {
            #[\Override]
            public function toPHP(mixed $value): ?AccountNumber
            {
                return is_string($value) ? new AccountNumber($value) : null;
            }

            #[\Override]
            public function toDb(mixed $value): ?string
            {
                return $value instanceof AccountNumber ? $value->digits : null;
            }
        });
        $this->identityMap = new IdentityMap();
        $this->ids         = new IdHistory(metadata: new MetadataRegistry(new AttributeReader()), hydrator: new ReadonlyHydrator($types), identityMap: $this->identityMap);
    }

    // ── The id ───────────────────────────────────────────────────────────

    /** Nor in the flush before that, when a listener persists the entity while it runs. */
    #[Test]
    public function anIdThatTheDatabaseGeneratesIsNoneBeforeTheInsert(): void
    {
        $entity = self::numbered(7);
        $this->ids->schedule($entity);
        self::assertSame([null, false], [$this->ids->idOf($entity), $this->ids->isInsert($entity)]);

        $this->expect($entity);
        self::assertSame([null, true], [$this->ids->idOf($entity), $this->ids->isInsert($entity)]);

        $this->insert($entity, 9);
        self::assertSame(9, $this->ids->idOf($entity));
    }

    #[Test]
    #[TestWith([0], 'an int')]
    #[TestWith([''], 'a text')]
    public function aDefaultIsNoIdUnlessTheEntityWasReadWithIt(int|string $default): void
    {
        $entity = new TextIdFixture();
        $entity->id = $default;
        self::assertNull($this->ids->idOf($entity));

        $this->identityMap->store(class: $entity::class, id: $default, entity: new TextIdFixture());
        self::assertNull($this->ids->idOf($entity), 'another has that row');

        $this->identityMap->store(class: $entity::class, id: $default, entity: $entity);
        self::assertSame($default, $this->ids->idOf($entity));
    }

    #[Test]
    public function anIdOfTheApplicationIsKnownBeforeTheInsert(): void
    {
        $entity = new AssignedKeyFixture(7, 'rent');
        $this->expect($entity);

        self::assertSame(7, $this->ids->idOf($entity));
    }

    #[Test]
    public function aPropertyThatIsNotSetIsNoId(): void
    {
        self::assertNull($this->ids->idOf(new GeneratedKeyFixture('g')));
    }

    #[Test]
    public function twoColumnsAreNoIdThatAKeyTakes(): void
    {
        self::assertNull($this->ids->idOf(new OrderLineFixture(orderId: 1, lineNo: 2, sku: 'x')));
    }

    #[Test]
    public function theIdOfAGhostIsKnownWithoutItsRow(): void
    {
        $ghost = self::ghost(7);
        $this->ids->trackGhost($ghost, 7);

        self::assertSame(7, $this->ids->idOf($ghost));
        self::assertTrue((new \ReflectionClass($ghost))->isUninitializedLazyObject($ghost));
    }

    /** Another session made it. It stands for a row all the same, so no relation inserts it. */
    #[Test]
    public function aGhostThatWasNotNotedIsReadForItsId(): void
    {
        $ghosts = [self::ghost(8), self::ghost(9)];
        self::assertSame(8, $this->ids->idOf($ghosts[0]));
        self::assertSame([true, false], array_map($this->ids->isReference(...), $ghosts));

        $this->ids->leave([$ghosts[0]]);
        self::assertFalse($this->ids->isReference($ghosts[0]), 'its row is gone');
    }

    /** One that was persisted and removed before the flush: what its property holds would be given as a key. */
    #[Test]
    public function oneThatNeverGotItsRowHasNoId(): void
    {
        $entity = self::numbered(7);
        $this->ids->schedule($entity);
        $this->ids->discard($entity);
        self::assertNull($this->ids->idOf($entity));
        self::assertTrue($this->ids->hasNoRow($entity));

        $this->expect($entity);
        self::assertTrue($this->ids->insert($entity), 'it is its first row all the same');
        self::assertNull($this->ids->lostRow($entity, 0));
    }

    // ── The flushes ──────────────────────────────────────────────────────

    /** Until then there is nothing to tell apart, and no entity is noted. */
    #[Test]
    public function theFlushesAreCountedFromTheFirstRemovalOn(): void
    {
        $entity = self::numbered(7);
        $this->expect($entity);
        $this->insert($entity, 7);
        $this->ids->expect([]);
        self::assertSame([0, 0], [$this->ids->flush, $this->ids->rowSince($entity)]);

        $this->ids->leave([$entity]);
        self::assertSame(1, $this->ids->flush);
        $this->expect($entity);
        self::assertSame([2, 2], [$this->ids->flush, $this->ids->rowSince($entity)], 'the row that it gets now');
        $this->insert($entity, 9);
        $this->ids->expect([]);
        self::assertSame([3, 2], [$this->ids->flush, $this->ids->rowSince($entity)]);
    }

    // ── The rows ─────────────────────────────────────────────────────────

    /** Row 7 is there until flush 1, row 9 in flush 3, and row 12 from flush 4 to flush 5. */
    #[Test]
    public function eachRowThatItLostIsKnownWithTheFlushesInWhichItWasThere(): void
    {
        $entity = self::numbered(7);
        $this->ids->leave([$entity]);
        self::assertNull($this->ids->lostRow($entity, 0), 'it has no other yet');
        $this->ids->expect([]);
        $this->expect($entity);
        $this->insert($entity, 9);
        $this->ids->leave([$entity]);
        $this->expect($entity);
        $this->insert($entity, 12);
        $this->ids->expect([]);
        $this->ids->leave([$entity]);
        $this->expect($entity);

        self::assertSame([7, 7, null, 9, 12, 12, null], array_map(fn(int $flush): mixed => $this->ids->lostRow($entity, $flush), range(0, 6)));
        self::assertFalse($this->ids->insert($entity), 'not its first row');
    }

    /** That it is removed once more says nothing of the row. */
    #[Test]
    public function aSecondRemovalDoesNotChangeWhenTheRowWasLost(): void
    {
        $entity = self::numbered(7);
        $this->ids->leave([$entity]);
        $this->ids->expect([]);
        $entity->id = 8;
        $this->ids->leave([$entity]);
        self::assertSame(2, $this->ids->flush);

        $this->expect($entity);
        self::assertSame([7, null], [$this->ids->lostRow($entity, 1), $this->ids->lostRow($entity, 2)]);
    }

    /** What referred to it means the row that it had, although it was to get another and did not. */
    #[Test]
    public function aRemovalBeforeItsNextRowDoesNotHideTheFormer(): void
    {
        $entity = self::numbered(7);
        $this->ids->leave([$entity]);
        $this->ids->schedule($entity);
        $this->ids->discard($entity);
        $this->ids->leave([$entity]);
        $this->expect($entity);

        self::assertSame(7, $this->ids->lostRow($entity, 1));
    }

    /** A key in a row is compared with it. */
    #[Test]
    public function aLostIdIsKeptAsTheDatabaseHasIt(): void
    {
        $account = new AccountFixture();
        $account->number = new AccountNumber('7');
        $line = new OrderLineFixture(orderId: 1, lineNo: 2, sku: 'x');
        $this->ids->leave([$account, $line]);
        $this->expect($account, $line);

        self::assertSame('7', $this->ids->lostRow($account, 1));
        self::assertSame(['order_id' => 1, 'line_no' => 2], $this->ids->lostRow($line, 1));
    }

    // ── Removed ──────────────────────────────────────────────────────────

    #[Test]
    public function oneThatIsOnlyMarkedHasItsRowStill(): void
    {
        $entities = [new TrashableFixture(1), new TrashableFixture(2), new TrashableFixture(3)];
        $this->ids->leave($entities, marked: [1 => ['id' => 2], 2 => []]);
        self::assertSame([$entities[1], $entities[2]], $this->ids->restorable());
        self::assertSame([true, false, false], array_map($this->ids->hasNoRow(...), $entities));
        self::assertSame([null, ['id' => 2], []], array_map($this->ids->markedRow(...), $entities), 'the last one was never read');

        $this->ids->leave([$entities[1]]);
        self::assertSame([$entities[2]], $this->ids->restorable(), 'deleted after all');
        self::assertSame([true, null], [$this->ids->hasNoRow($entities[1]), $this->ids->markedRow($entities[1])]);
    }

    #[Test]
    public function oneThatIsBackIsNotRemovedAnyMore(): void
    {
        [$marked, $deleted] = [new TrashableFixture(1), new TrashableFixture(2)];
        $this->ids->leave([$marked, $deleted], marked: [['id' => 1]]);
        array_map($this->ids->back(...), [$marked, $deleted]);

        self::assertSame([], $this->ids->restorable());
        self::assertSame([false, false], array_map($this->ids->hasNoRow(...), [$marked, $deleted]));
    }

    /** No key may name it, unless this flush gives it a row. */
    #[Test]
    public function oneWithoutARowStaysAwayUntilAFlushInsertsIt(): void
    {
        $entity = self::numbered(7);
        self::assertFalse($this->ids->staysAway($entity));
        $this->ids->leave([$entity]);
        self::assertSame([true, false], [$this->ids->staysAway($entity), $this->ids->isInsert($entity)]);

        $this->expect($entity);
        self::assertSame([false, true], [$this->ids->staysAway($entity), $this->ids->isInsert($entity)]);
    }

    /** What the unit of work does before the inserts of a flush. */
    private function expect(Entity ...$entities): void
    {
        array_map($this->ids->schedule(...), $entities);
        $this->ids->expect(array_combine(array_map(spl_object_id(...), $entities), $entities));
    }

    /** What it does with an entity whose id the database generates. */
    private function insert(DefaultIdFixture $entity, int $id): void
    {
        $this->ids->insert($entity);
        $entity->id = $id;
    }

    private static function numbered(int $id): DefaultIdFixture
    {
        $entity = new DefaultIdFixture();
        $entity->id = $id;

        return $entity;
    }

    private static function ghost(int $id): DefaultIdFixture
    {
        return (new \ReflectionClass(DefaultIdFixture::class))->newLazyGhost(static function (DefaultIdFixture $entity) use ($id): void {
            $entity->id = $id;
        });
    }
}
