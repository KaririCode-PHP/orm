<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Query;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Query\OrderBy;
use KaririCode\ORM\Core\Query\QueryBuilder;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Specification\RawFragmentSpecification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── QueryBuilderSqlTest ──────────────────────────────────────────────

/** The exact SQL and bindings QueryBuilder compiles (UserFixture in QueryBuilderTest). */
final class QueryBuilderSqlTest extends TestCase
{
    #[Test]
    public function anOperatorCannotSupplySql(): void
    {
        $this->expectException(QueryDefinitionException::class);
        $this->builder()->where('status', '= 1 OR 1=1 --', 'x');
    }

    #[Test]
    public function aProjectionCannotSupplySql(): void
    {
        $this->expectException(QueryDefinitionException::class);
        $this->builder()->build(['id FROM other_table --']);
    }

    #[Test]
    public function everyClauseInItsPlace(): void
    {
        $fragment = $this->builder()
            ->join('JOIN teams t ON t.id = users.team_id')
            ->join('LEFT JOIN roles r ON r.id = users.role_id')
            ->where('status', '=', 'active')
            ->orWhere('createdAt', '<', '2026-01-01')
            ->andWhere('email', 'LIKE', '%@example.com')
            ->orderBy(OrderBy::desc('created_at'))
            ->orderBy(OrderBy::asc('email'))
            ->limit(10)
            ->offset(20)
            ->build(['users.id', 'users.email']);

        self::assertSame(
            'SELECT users.id, users.email FROM users JOIN teams t ON t.id = users.team_id LEFT JOIN roles r ON r.id = users.role_id'
            . ' WHERE (status = :status_0) OR (created_at < :created_at_1) AND (email LIKE :email_2)'
            . ' ORDER BY created_at DESC, email ASC LIMIT 10 OFFSET 20',
            $fragment->sql,
        );
        self::assertSame(['status_0' => 'active', 'created_at_1' => '2026-01-01', 'email_2' => '%@example.com'], $fragment->bindings);
    }

    #[Test]
    public function inListsAreNumberedPerCall(): void
    {
        $fragment = $this->builder()
            ->whereIn('status', ['a', 'b'])
            ->whereIn('status', ['c'])
            ->where('email', '=', 'x')
            ->build();

        self::assertSame(
            'SELECT * FROM users WHERE (status IN (:in_status_1_0, :in_status_1_1)) AND (status IN (:in_status_2_0)) AND (email = :email_2)',
            $fragment->sql,
        );
        self::assertSame(['in_status_1_0' => 'a', 'in_status_1_1' => 'b', 'in_status_2_0' => 'c', 'email_2' => 'x'], $fragment->bindings);
    }

    #[Test]
    public function aQualifiedColumnGetsAValidPlaceholder(): void
    {
        $fragment = $this->builder()->where('u.email', '=', 'x')->whereIn('u.status', ['a'])->build();

        self::assertSame('SELECT * FROM users WHERE (u.email = :u_email_0) AND (u.status IN (:in_u_status_2_0))', $fragment->sql);
        self::assertSame(['u_email_0' => 'x', 'in_u_status_2_0' => 'a'], $fragment->bindings);

        $connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
        $connection->execute('CREATE TABLE users (email TEXT, status TEXT)');
        $connection->execute("INSERT INTO users VALUES ('x', 'a'), ('y', 'a')");
        self::assertSame(
            [['email' => 'x']],
            $connection->fetchAll('SELECT u.email FROM users u WHERE (u.email = :u_email_0) AND (u.status IN (:in_u_status_2_0))', $fragment->bindings),
        );
    }

    #[Test]
    public function specificationsAreTrimmedAndKeepTheirOwnBoolean(): void
    {
        $fragment = $this->builder()
            ->whereNull('email')
            ->withSpecification(new RawFragmentSpecification(SqlFragment::of('  or status = :s', ['s' => 'x'])))
            ->withSpecification(new RawFragmentSpecification(SqlFragment::of('AND created_at > :t', ['t' => 1])))
            ->whereNotNull('status')
            ->build();

        self::assertSame(
            'SELECT * FROM users WHERE (email IS NULL) OR (status = :s) AND (created_at > :t) AND (status IS NOT NULL)',
            $fragment->sql,
        );
        self::assertSame(['s' => 'x', 't' => 1], $fragment->bindings);
    }

    #[Test]
    public function countKeepsTheConditionsAndDropsThePaging(): void
    {
        $fragment = $this->builder()->where('status', '=', 'active')->limit(5)->offset(5)->buildCount();

        self::assertSame('SELECT COUNT(*) AS cnt FROM users WHERE (status = :status_0)', $fragment->sql);
        self::assertSame(['status_0' => 'active'], $fragment->bindings);
    }

    /** @return iterable<string, array{\Closure(QueryBuilder): QueryBuilder}> */
    public static function steps(): iterable
    {
        yield 'where'             => [static fn(QueryBuilder $q): QueryBuilder => $q->where('status', '=', 'a')];
        yield 'whereNull'         => [static fn(QueryBuilder $q): QueryBuilder => $q->whereNull('email')];
        yield 'whereNotNull'      => [static fn(QueryBuilder $q): QueryBuilder => $q->whereNotNull('email')];
        yield 'whereIn'           => [static fn(QueryBuilder $q): QueryBuilder => $q->whereIn('status', ['a'])];
        yield 'empty whereIn'     => [static fn(QueryBuilder $q): QueryBuilder => $q->whereIn('status', [])];
        yield 'withSpecification' => [static fn(QueryBuilder $q): QueryBuilder => $q->withSpecification(new RawFragmentSpecification(SqlFragment::of('1 = 1')))];
        yield 'orderBy'           => [static fn(QueryBuilder $q): QueryBuilder => $q->orderBy(OrderBy::asc('email'))];
        yield 'limit'             => [static fn(QueryBuilder $q): QueryBuilder => $q->limit(1)];
        yield 'offset'            => [static fn(QueryBuilder $q): QueryBuilder => $q->offset(1)];
        yield 'join'              => [static fn(QueryBuilder $q): QueryBuilder => $q->join('JOIN t ON true')];
    }

    /** @param \Closure(QueryBuilder): QueryBuilder $step */
    #[DataProvider('steps')]
    #[Test]
    public function everyStepReturnsANewBuilder(\Closure $step): void
    {
        $original = $this->builder();
        $changed  = $step($original);

        self::assertNotSame($original, $changed);
        self::assertSame('SELECT * FROM users', $original->build()->sql);
        self::assertNotSame('SELECT * FROM users', $changed->build()->sql);
    }

    /** @return iterable<string, array{string}> */
    public static function forgedNames(): iterable
    {
        yield 'leading digit'     => ['1users'];
        yield 'trailing SQL'      => ['name; DROP TABLE users'];
        yield 'three-part name'   => ['a.b.c'];
    }

    #[DataProvider('forgedNames')]
    #[Test]
    #[Group('fail-closed')]
    public function anUnmappedNameMustBeAPlainIdentifier(string $name): void
    {
        $this->expectException(QueryDefinitionException::class);
        $this->builder()->where($name, '=', 1);
    }

    #[Test]
    public function orderByMapsAPropertyToItsColumn(): void
    {
        self::assertSame('SELECT * FROM users ORDER BY created_at DESC', $this->builder()->orderBy(OrderBy::desc('createdAt'))->build()->sql);
    }

    #[DataProvider('forgedNames')]
    #[Test]
    #[Group('fail-closed')]
    public function anOrderByColumnMustBeAPlainIdentifier(string $name): void
    {
        $this->expectException(QueryDefinitionException::class);
        $this->builder()->orderBy(OrderBy::asc($name));
    }

    private function builder(): QueryBuilder
    {
        return new QueryBuilder((new AttributeReader())->read(UserFixture::class));
    }
}
