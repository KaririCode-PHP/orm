<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Query;

use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Query\OrderBy;
use KaririCode\ORM\Core\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── QueryBuilderTest ─────────────────────────────────────────────────

final class QueryBuilderTest extends TestCase
{
    private ClassMetadata $metadata;

    protected function setUp(): void
    {
        $registry       = new MetadataRegistry(new AttributeReader());
        $this->metadata = $registry->get(UserFixture::class);
    }

    #[Test]
    public function buildSelectAll(): void
    {
        $qb   = new QueryBuilder($this->metadata);
        $frag = $qb->build();

        self::assertSame('SELECT * FROM users', $frag->sql);
        self::assertSame([], $frag->bindings);
    }

    #[Test]
    public function buildWithWhereCondition(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->where('status', '=', 'active');
        $frag = $qb->build();

        self::assertStringContainsString('WHERE', $frag->sql);
        self::assertStringContainsString('status = :status_0', $frag->sql);
        self::assertSame('active', $frag->bindings['status_0']);
    }

    #[Test]
    public function buildWithMultipleConditions(): void
    {
        $qb = (new QueryBuilder($this->metadata))
            ->where('status', '=', 'active')
            ->andWhere('email', 'LIKE', '%@example.com');

        $frag = $qb->build();
        self::assertStringContainsString('AND', $frag->sql);
        self::assertCount(2, $frag->bindings);
    }

    #[Test]
    public function buildWithOrderBy(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->orderBy(OrderBy::desc('created_at'));
        $frag = $qb->build();

        self::assertStringContainsString('ORDER BY created_at DESC', $frag->sql);
    }

    #[Test]
    public function buildWithLimit(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->limit(10);
        $frag = $qb->build();

        self::assertStringContainsString('LIMIT 10', $frag->sql);
    }

    #[Test]
    public function buildWithOffset(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->offset(20);
        $frag = $qb->build();

        self::assertStringContainsString('OFFSET 20', $frag->sql);
    }

    #[Test]
    public function buildCount(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->where('status', '=', 'active');
        $frag = $qb->buildCount();

        self::assertStringContainsString('SELECT COUNT(*) AS cnt FROM users', $frag->sql);
        self::assertStringContainsString('WHERE', $frag->sql);
    }

    #[Test]
    public function whereInEmptyProducesNeverTrue(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->whereIn('status', []);
        $frag = $qb->build();

        self::assertStringContainsString('1 = 0', $frag->sql);
    }

    #[Test]
    public function whereInWithValues(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->whereIn('status', ['a', 'b', 'c']);
        $frag = $qb->build();

        self::assertStringContainsString('status IN (', $frag->sql);
        self::assertCount(3, $frag->bindings);
    }

    #[Test]
    public function whereNullAndNotNull(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->whereNull('email');
        $frag = $qb->build();
        self::assertStringContainsString('email IS NULL', $frag->sql);

        $qb2   = (new QueryBuilder($this->metadata))->whereNotNull('email');
        $frag2 = $qb2->build();
        self::assertStringContainsString('email IS NOT NULL', $frag2->sql);
    }

    #[Test]
    public function builderIsImmutable(): void
    {
        $original = new QueryBuilder($this->metadata);
        $modified = $original->where('status', '=', 'active');

        // Original must be unaffected
        $fragOriginal = $original->build();
        self::assertStringNotContainsString('WHERE', $fragOriginal->sql);

        $fragModified = $modified->build();
        self::assertStringContainsString('WHERE', $fragModified->sql);
    }
}
