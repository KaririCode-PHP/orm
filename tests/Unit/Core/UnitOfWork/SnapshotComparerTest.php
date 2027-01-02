<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork;

use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\UnitOfWork\ChangeSet;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\DraftFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\MarginsFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SnapshotComparerTest ─────────────────────────────────────────────

/**
 * ARFA 1.3, P1, for the values of the unit of work: a snapshot and a change
 * set hold what the database would store, so they stay as they were when the
 * entity, or an object that it holds, is changed in place (SPEC-001 §17).
 */
#[CoversClass(ChangeSet::class)]
#[CoversClass(ReadonlyHydrator::class)]
#[CoversClass(SnapshotComparer::class)]
final class SnapshotComparerTest extends TestCase
{
    private const array TAKEN = [
        'id'          => 1,
        'title'       => 'First',
        'tags'        => '["new"]',
        'due_at'      => '2027-01-01 09:00:00.000000',
        'options'     => '{"lang":"pt"}',
        'margin_top'  => 10,
        'margin_side' => 20,
    ];

    private const array CHANGED = [
        'title'      => ['First', 'Second'],
        'tags'       => ['["new"]', '["new","late"]'],
        'due_at'     => ['2027-01-01 09:00:00.000000', '2027-01-02 09:00:00.000000'],
        'options'    => ['{"lang":"pt"}', '{"lang":"en"}'],
        'margin_top' => [10, 15],
    ];

    #[Test]
    public function neitherASnapshotNorAChangeSetFollowsTheEntity(): void
    {
        $comparer = new SnapshotComparer(new ReadonlyHydrator(new TypeRegistry()));
        $metadata = (new AttributeReader())->read(DraftFixture::class);
        $dueAt    = new \DateTime('2027-01-01 09:00:00', new \DateTimeZone('UTC'));
        $draft    = new DraftFixture($dueAt, (object) ['lang' => 'pt'], new MarginsFixture(top: 10, side: 20));
        $snapshot = $comparer->snapshot($metadata, $draft);

        $draft->title         = 'Second';
        $draft->tags[]        = 'late';
        $draft->options->lang = 'en';
        $draft->margins->top  = 15;
        $dueAt->modify('+1 day');
        $changes = $comparer->compare(metadata: $metadata, entity: $draft, snapshot: $snapshot);

        self::assertSame(self::TAKEN, $snapshot);
        self::assertSame(self::CHANGED, $changes->all(), 'what changed in place is a change');

        $draft->options->lang = 'es';
        $draft->margins->top  = 0;
        $dueAt->modify('+1 day');

        self::assertSame(self::CHANGED, $changes->all());
    }
}
