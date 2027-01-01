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
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AccountFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AccountNumber;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\GeneratedKeyFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\OrderLineFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\TransferFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ForeignKeySyncTest ───────────────────────────────────────────────

/** When two ids are the same one, and which references a row waits for; the order of the sides is in the regression tests. */
#[CoversClass(ForeignKeySync::class)]
final class ForeignKeySyncTest extends TestCase
{
    private ForeignKeySync $keys;

    protected function setUp(): void
    {
        $this->keys = new ForeignKeySync(new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()));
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

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Cannot modify readonly property');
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
        $this->keys->trackGhost($ghost, new AccountNumber('7'));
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

    /** A has_many of transfers, which refer to its owner by $foreignKey. */
    private static function collection(string $foreignKey): RelationMetadata
    {
        return new RelationMetadata(
            propertyName: 'transfers',
            type: Relation::HAS_MANY,
            targetEntity: TransferFixture::class,
            foreignKey: $foreignKey,
            ownerKey: 'id',
            fetch: RelationLoadMode::LAZY,
            cascade: ['persist'],
            pivotTable: null,
            pivotForeignKey: null,
            pivotRelatedKey: null,
            polymorphic: false,
            morphType: null,
            morphClass: null,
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
