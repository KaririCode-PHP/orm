<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Query;

use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Query\OrderBy;
use KaririCode\ORM\Query\QueryBuilder;
use PHPUnit\Framework\TestCase;

// ── Fixture ──────────────────────────────────────────────────────────

#[Entity(table: 'users')]
final class UserFixture implements EntityContract
{
    #[Id]
    #[Column(name: 'id', type: 'uuid')]
    public readonly string $id;

    #[Column(name: 'email', type: 'string')]
    public readonly string $email;

    #[Column(name: 'status', type: 'string')]
    public readonly string $status;

    #[Column(name: 'created_at', type: 'datetime_immutable')]
    public readonly \DateTimeImmutable $createdAt;
}

// ── QueryBuilderTest ─────────────────────────────────────────────────

final class QueryBuilderTest extends TestCase
{
    private ClassMetadata $metadata;

    protected function setUp(): void
    {
        $registry       = new MetadataRegistry(new AttributeReader());
        $this->metadata = $registry->get(UserFixture::class);
    }

    public function testBuildSelectAll(): void
    {
        $qb   = new QueryBuilder($this->metadata);
        $frag = $qb->build();

        self::assertSame('SELECT * FROM users', $frag->sql);
        self::assertSame([], $frag->bindings);
    }

    public function testBuildWithWhereCondition(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->where('status', '=', 'active');
        $frag = $qb->build();

        self::assertStringContainsString('WHERE', $frag->sql);
        self::assertStringContainsString('status = :status_0', $frag->sql);
        self::assertSame('active', $frag->bindings['status_0']);
    }

    public function testBuildWithMultipleConditions(): void
    {
        $qb = (new QueryBuilder($this->metadata))
            ->where('status', '=', 'active')
            ->andWhere('email', 'LIKE', '%@example.com');

        $frag = $qb->build();
        self::assertStringContainsString('AND', $frag->sql);
        self::assertCount(2, $frag->bindings);
    }

    public function testBuildWithOrderBy(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->orderBy(OrderBy::desc('created_at'));
        $frag = $qb->build();

        self::assertStringContainsString('ORDER BY created_at DESC', $frag->sql);
    }

    public function testBuildWithLimit(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->limit(10);
        $frag = $qb->build();

        self::assertStringContainsString('LIMIT 10', $frag->sql);
    }

    public function testBuildWithOffset(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->offset(20);
        $frag = $qb->build();

        self::assertStringContainsString('OFFSET 20', $frag->sql);
    }

    public function testBuildCount(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->where('status', '=', 'active');
        $frag = $qb->buildCount();

        self::assertStringContainsString('SELECT COUNT(*) AS cnt FROM users', $frag->sql);
        self::assertStringContainsString('WHERE', $frag->sql);
    }

    public function testWhereInEmptyProducesNeverTrue(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->whereIn('status', []);
        $frag = $qb->build();

        self::assertStringContainsString('1 = 0', $frag->sql);
    }

    public function testWhereInWithValues(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->whereIn('status', ['a', 'b', 'c']);
        $frag = $qb->build();

        self::assertStringContainsString('status IN (', $frag->sql);
        self::assertCount(3, $frag->bindings);
    }

    public function testWhereNullAndNotNull(): void
    {
        $qb   = (new QueryBuilder($this->metadata))->whereNull('email');
        $frag = $qb->build();
        self::assertStringContainsString('email IS NULL', $frag->sql);

        $qb2   = (new QueryBuilder($this->metadata))->whereNotNull('email');
        $frag2 = $qb2->build();
        self::assertStringContainsString('email IS NOT NULL', $frag2->sql);
    }

    public function testBuilderIsImmutable(): void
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
