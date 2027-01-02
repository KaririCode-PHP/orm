<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork;

use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Mapping\RelationMetadata;
use KaririCode\ORM\Core\Relation\RelationLoadMode;
use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use KaririCode\ORM\Exception\PropertyNotWritableException;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AccountFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AccountNumber;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\DefaultIdFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\GeneratedKeyFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\OrderLineFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\TransferFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── ForeignKeySyncTest ───────────────────────────────────────────────

/** When two ids are the same one, and which references a row waits for; the order of the sides is in the regression tests. */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(IdHistory::class)]
final class ForeignKeySyncTest extends TestCase
{
    private ForeignKeySync $keys;

    private IdHistory $ids;

    protected function setUp(): void
    {
        $metadata   = new MetadataRegistry(new AttributeReader());
        $hydrator   = new ReadonlyHydrator(new TypeRegistry());
        $this->ids  = new IdHistory($metadata, $hydrator);
        $this->keys = new ForeignKeySync(metadata: $metadata, hydrator: $hydrator, ids: $this->ids);
    }

    #[Test]
    public function anEqualObjectIsTheSameId(): void
    {
        $number = new AccountNumber('7');
        $transfer = new TransferFixture($number);
        $transfer->account = self::account('7');

        self::assertSame([], $this->keys->sync($transfer));
        self::assertSame($number, $transfer->accountNumber, 'the readonly key is not written again');
    }

    #[Test]
    public function anotherObjectIsAnotherId(): void
    {
        $transfer = new TransferFixture(new AccountNumber('7'));
        $transfer->account = self::account('8');

        $this->expectException(PropertyNotWritableException::class);
        $this->keys->sync($transfer);
    }

    #[Test]
    public function aNumberIsTheSameIdAsItsText(): void
    {
        $transfer = new TransferFixture();
        $transfer->approverId = '7';
        $transfer->approver = self::generated(7);

        self::assertSame([], $this->keys->sync($transfer));
        self::assertSame('7', $transfer->approverId, 'the property takes no int');
    }

    /** It held the transfer before the key changed, so it gives nothing. */
    #[Test]
    public function aParentIsTheOneInTheRowAlsoWhenOnlyTheRowHasItsIdAsANumber(): void
    {
        $transfer = new TransferFixture();
        $transfer->approverId = '8';
        $this->keys->hold(child: $transfer, parent: self::generated(7), relation: self::collection('approver_id'));

        $this->keys->sync($transfer, ['approver_id' => 7]);

        self::assertSame('8', $transfer->approverId);
    }

    #[Test]
    public function aParentMayLetARowGoFromOneCollectionAndKeepItInAnother(): void
    {
        [$approves, $batches] = [self::collection('approver_id'), self::collection('batch_id')];
        [$one, $other] = [self::generated(7), self::generated(8)];
        $transfer = new TransferFixture();
        $transfer->approverId = '8';
        $transfer->batchId = 7;
        $this->keys->hold(child: $transfer, parent: $other, relation: $approves);
        $this->keys->hold(child: $transfer, parent: $one, relation: $batches);
        $this->keys->hold(child: $transfer, parent: $one, relation: $approves);
        $this->keys->sync($transfer, ['approver_id' => '8', 'batch_id' => 7]);
        self::assertSame('7', $transfer->approverId, 'gained by the first');

        $this->keys->forget();
        $this->keys->hold(child: $transfer, parent: $other, relation: $approves);
        $this->keys->hold(child: $transfer, parent: $one, relation: $batches);
        $this->keys->sync($transfer, ['approver_id' => '7', 'batch_id' => 7]);

        self::assertSame(['8', 7], [$transfer->approverId, $transfer->batchId], 'the other still holds it');
    }

    /** Of two parents that gained the transfer, the key changed by hand names the one that comes last. */
    #[Test]
    public function aParentThatTheKeyNamesAlreadyGainsNothing(): void
    {
        $transfer = new TransferFixture();
        $transfer->approverId = '8';
        foreach ([self::generated(7), self::generated(8)] as $parent) {
            $this->keys->hold(child: $transfer, parent: $parent, relation: self::collection('approver_id'));
        }
        $this->keys->sync($transfer, ['approver_id' => '3']);

        self::assertSame('7', $transfer->approverId, 'the one that it does not name');
    }

    #[Test]
    public function aKeyWithoutAPropertyIsLeftToTheApplication(): void
    {
        $transfer = new TransferFixture();
        $transfer->origin = self::generated(7);

        self::assertSame([], $this->keys->sync($transfer));
    }

    #[Test]
    public function aReferenceNotReadYetIsReadForAColumnThatIsNotItsId(): void
    {
        $ghost = (new \ReflectionClass(AccountFixture::class))->newLazyGhost(static function (AccountFixture $account): void {
            $account->number = new AccountNumber('7');
            $account->alias = 'rent';
        });
        $this->ids->trackGhost($ghost, new AccountNumber('7'));
        $transfer = new TransferFixture(new AccountNumber('7'));
        $transfer->account = $ghost;
        $this->keys->sync($transfer);
        self::assertTrue((new \ReflectionClass($ghost))->isUninitializedLazyObject($ghost), 'its id is known without its row');

        $transfer->payee = $ghost;
        $this->keys->sync($transfer);
        self::assertSame('rent', $transfer->payeeAlias);
    }

    #[Test]
    public function aRowWaitsForEveryReferenceWithoutAnIdThatAnUpdateCanWrite(): void
    {
        $transfer = new TransferFixture();
        $transfer->approver = new GeneratedKeyFixture('a');
        $transfer->payee = new AccountFixture();
        $transfer->batch = new GeneratedKeyFixture('only an INSERT writes this key');
        $transfer->origin = new GeneratedKeyFixture('this one has no property');
        $transfer->line = new OrderLineFixture(orderId: 1, lineNo: 2, sku: 'x');

        self::assertSame([$transfer->payee, $transfer->approver], $this->keys->sync($transfer, []));
        self::assertNull($transfer->lineId, 'an id of two columns gives no key');
    }

    /** The 0 that it holds until then is no id, and the row waits for the one that the database generates. */
    #[Test]
    public function aParentGivesNoKeyBeforeItsInsert(): void
    {
        $parent = new DefaultIdFixture();
        $transfer = new TransferFixture();
        $transfer->approverId = '7';
        $this->expect($parent);
        $this->keys->hold(child: $transfer, parent: $parent, relation: self::collection('approver_id'));
        self::assertSame([$parent], $this->keys->sync($transfer, ['approver_id' => 7]));
        self::assertSame('7', $transfer->approverId);

        $this->insert($parent, 9);
        self::assertSame([], $this->keys->sync($transfer, ['approver_id' => 7]));
        self::assertSame('9', $transfer->approverId);
    }

    #[Test]
    #[TestWith(['7', '9'], 'its key is as it was')]
    #[TestWith(['8', '8'], 'its key was changed by hand')]
    public function aParentInsertedAgainGivesItsNewIdToWhatItHolds(string $key, string $then): void
    {
        $parent = new DefaultIdFixture();
        $parent->id = 7;
        $transfer = new TransferFixture();
        $transfer->approverId = $key;
        $this->ids->leave([$parent]);
        $this->expect($parent);
        $this->keys->hold(child: $transfer, parent: $parent, relation: self::collection('approver_id'));
        self::assertSame($key === $then ? [] : [$parent], $this->keys->sync($transfer, ['approver_id' => '7']));

        $this->insert($parent, 9);
        $this->keys->sync($transfer, ['approver_id' => '7']);
        self::assertSame($then, $transfer->approverId);
    }

    /**
     * The reviewer got two other rows while the transfer was removed.
     *
     * @param array<string, mixed>|null $row
     */
    #[Test]
    #[TestWith(['reference', null], 'a reference to it, of one that gets another row')]
    #[TestWith(['reference', ['reviewer_id' => 7]], 'a reference to it, of one that is restored')]
    #[TestWith(['collection', null], 'its collection, with one that gets another row')]
    #[TestWith(['collection', ['reviewer_id' => 7]], 'its collection, with one that is restored')]
    public function oneThatWasRemovedFollowsWhenItComesBack(string $side, ?array $row): void
    {
        $reviewer = new DefaultIdFixture();
        $reviewer->id = 7;
        $transfer = new TransferFixture();
        $transfer->reviewerId = 7;
        if ($side === 'reference') {
            $transfer->reviewer = $reviewer;
            $this->keys->trackReference($transfer, 'reviewer');
        } else {
            $this->keys->hold(child: $transfer, parent: $reviewer, relation: self::collection('reviewer_id'), before: true);
        }
        $this->ids->leave([$transfer]);
        foreach ([9, 12] as $id) {
            $this->ids->leave([$reviewer]);
            $this->expect($reviewer);
            $this->insert($reviewer, $id);
        }
        $this->keys->sync($transfer, $row);
        self::assertSame(12, $transfer->reviewerId);

        $this->keys->forget();
        $transfer->reviewerId = 7;
        $this->keys->noteKeys($transfer, ['reviewer_id']);
        if ($side === 'collection') {
            $this->keys->hold(child: $transfer, parent: $reviewer, relation: self::collection('reviewer_id'), before: true);
        }
        $this->keys->sync($transfer, ['reviewer_id' => 7]);
        self::assertSame(7, $transfer->reviewerId, 'by now that is another row');
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function aParentThatGainedItOutdoesOneThatHeldItWhenItWasRemoved(bool $gainedFirst): void
    {
        [$held, $gained] = [self::generated(7), self::generated(8)];
        $transfer = new TransferFixture();
        foreach ($gainedFirst ? [$gained, $held] : [$held, $gained] as $parent) {
            $this->keys->hold(child: $transfer, parent: $parent, relation: self::collection('approver_id'), before: $parent === $held);
        }

        self::assertSame([$gained], $this->keys->parentsOf($transfer), 'the one whose insert it waits for');
        $this->keys->sync($transfer);
        self::assertSame('8', $transfer->approverId);
    }

    #[Test]
    #[TestWith([null, '7'], 'it has no key')]
    #[TestWith(['8', '8'], 'it has one')]
    public function aParentThatHeldItWhenItWasRemovedLeavesItItsKey(?string $key, string $then): void
    {
        $transfer = new TransferFixture();
        $transfer->approverId = $key;
        $this->keys->hold(child: $transfer, parent: self::generated(7), relation: self::collection('approver_id'), before: true);

        $this->keys->sync($transfer);

        self::assertSame($then, $transfer->approverId);
    }

    /** Otherwise it would be inserted without the id that the parent gets. */
    #[Test]
    #[TestWith([7, 0], 'the one in its key')]
    #[TestWith([null, 1], 'the last one, for it has no key')]
    public function anInsertWaitsForTheParentThatGivesTheKey(?int $key, int $giver): void
    {
        $parents = [new DefaultIdFixture(), new DefaultIdFixture()];
        [$parents[0]->id, $parents[1]->id] = [7, 8];
        $transfer = new TransferFixture();
        $transfer->reviewerId = $key;
        $this->ids->leave($parents);
        $this->expect(...$parents);
        foreach ($parents as $parent) {
            $this->keys->hold(child: $transfer, parent: $parent, relation: self::collection('reviewer_id'), before: true);
        }
        self::assertSame([$parents[$giver]], $this->keys->parentsOf($transfer));

        $this->insert($parents[$giver], 9);
        $this->keys->sync($transfer);
        self::assertSame(9, $transfer->reviewerId);
    }

    // ── The parent that a removal carries over from ──────────────────────

    /**
     * The parent has been there since a flush after the first removal, and its relation does not cascade persist.
     *
     * @param array<string, mixed>|null $row
     */
    #[Test]
    #[TestWith([7, ['reviewer_id' => 7], false], 'the key is of an older row with that id')]
    #[TestWith([7, ['reviewer_id' => 3], true], 'the key was changed by hand')]
    #[TestWith([7, null, true], 'the entity has no row yet')]
    #[TestWith([3, ['reviewer_id' => 7], false], 'the key was changed to another')]
    public function aKeyNamesTheRowThatHasItsId(int $key, ?array $row, bool $isParent): void
    {
        $parent = new DefaultIdFixture();
        $this->ids->leave([new DefaultIdFixture()]);
        $this->expect($parent);
        $this->insert($parent, 7);
        $this->keys->forget();
        $transfer = new TransferFixture();
        $transfer->reviewerId = $key;
        $holder = [$parent, self::collection('reviewer_id', cascade: []), false];

        self::assertSame($isParent, $this->keys->isParent(child: $transfer, holder: $holder, row: $row));
    }

    /**
     * A flush that read or wrote the entity saw the row that its key names.
     *
     * @param 'read'|'updated'|'inserted again' $seen
     */
    #[Test]
    #[TestWith(['read'])]
    #[TestWith(['updated'])]
    #[TestWith(['inserted again'])]
    public function oneThatAFlushSawSinceThenIsThatParents(string $seen): void
    {
        $parent = new DefaultIdFixture();
        $transfer = new TransferFixture();
        $transfer->reviewerId = 7;
        $this->ids->leave([$transfer]);
        $this->expect($parent);
        $this->insert($parent, 7);
        match ($seen) {
            'read'           => $this->keys->noteRow($transfer),
            'updated'        => $this->keys->noteKeys($transfer, ['reviewer_id']),
            'inserted again' => $this->keys->sync($transfer),
        };
        $holder = [$parent, self::collection('reviewer_id', cascade: []), false];

        self::assertTrue($this->keys->isParent(child: $transfer, holder: $holder, row: ['reviewer_id' => 7]));
    }

    // ── The keys that a row is given again ───────────────────────────────

    /**
     * @param array<string, mixed>|null $row
     * @param list<string>              $again
     */
    #[Test]
    #[TestWith([['reviewer_id' => 7], ['reviewer_id']], 'the same number, for another row')]
    #[TestWith([['reviewer_id' => 3], []], 'another number, which is a change as it is')]
    #[TestWith([null, []], 'no row yet')]
    public function aKeyIsGivenAgainWhenItsRowIsAnother(?array $row, array $again): void
    {
        $reviewer = new DefaultIdFixture();
        $transfer = new TransferFixture();
        $transfer->reviewerId = 7;
        $this->ids->leave([new DefaultIdFixture()]);
        $this->expect($reviewer);
        $this->insert($reviewer, 7);
        $transfer->reviewer = $reviewer;
        $this->keys->sync($transfer, $row);
        self::assertSame($again, $this->keys->keysToWrite($transfer));

        $transfer->reviewerId = null;
        self::assertSame([], $this->keys->keysToWrite($transfer), 'cleared since then, which is a change too');
        $transfer->reviewerId = 7;
        $this->keys->forget();
        self::assertSame([], $this->keys->keysToWrite($transfer), 'one flush writes it');
    }

    /** The reference is another object, for the row that was there when the key was set. */
    #[Test]
    public function aKeyIsNotGivenAgainWhenItsRowIsTheSame(): void
    {
        $transfer = new TransferFixture();
        $transfer->approverId = '7';
        $this->ids->leave([new DefaultIdFixture()]);
        $transfer->approver = self::generated(7);
        $this->keys->sync($transfer, ['approver_id' => '7']);

        self::assertSame([], $this->keys->keysToWrite($transfer));
    }

    /** No foreign key constrains it, so the database leaves it as it is. */
    #[Test]
    public function aPolymorphicKeyIsNotGivenAgain(): void
    {
        $parent = new DefaultIdFixture();
        $transfer = new TransferFixture();
        $transfer->reviewerId = 7;
        $this->ids->leave([new DefaultIdFixture()]);
        $this->expect($parent);
        $this->insert($parent, 7);
        $this->keys->hold(child: $transfer, parent: $parent, relation: self::collection('reviewer_id', morphType: 'reviewer_type'));
        $this->keys->sync($transfer, ['reviewer_id' => 7, 'reviewer_type' => 'default']);

        self::assertSame([], $this->keys->keysToWrite($transfer));
    }

    /** What the unit of work does before the inserts of a flush. */
    private function expect(DefaultIdFixture ...$entities): void
    {
        array_map($this->ids->schedule(...), $entities);
        $this->ids->expect(array_combine(array_map(spl_object_id(...), $entities), $entities));
    }

    /** What it does with an entity whose id the database generates. */
    private function insert(DefaultIdFixture $entity, int $id): void
    {
        $this->keys->sync($entity);
        $entity->id = $id;
    }

    /**
     * A has_many of transfers, which refer to its owner by $foreignKey.
     *
     * @param list<'persist'|'remove'> $cascade
     */
    private static function collection(string $foreignKey, array $cascade = ['persist'], ?string $morphType = null): RelationMetadata
    {
        return new RelationMetadata(
            propertyName: 'transfers',
            type: Relation::HAS_MANY,
            targetEntity: TransferFixture::class,
            foreignKey: $foreignKey,
            ownerKey: 'id',
            fetch: RelationLoadMode::LAZY,
            cascade: $cascade,
            pivotTable: null,
            pivotForeignKey: null,
            pivotRelatedKey: null,
            polymorphic: $morphType !== null,
            morphType: $morphType,
            morphClass: $morphType === null ? null : 'default',
        );
    }

    private static function account(string $digits): AccountFixture
    {
        $account = new AccountFixture();
        $account->number = new AccountNumber($digits);

        return $account;
    }

    private static function generated(int $id): GeneratedKeyFixture
    {
        $generated = new GeneratedKeyFixture('g');
        (new \ReflectionProperty($generated, 'id'))->setValue($generated, $id);

        return $generated;
    }
}
