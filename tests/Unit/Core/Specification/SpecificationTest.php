<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Specification;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Query\UnsafeQueryRule;
use KaririCode\ORM\Core\Specification\AbstractSpecification;
use KaririCode\ORM\Exception\UnsafeQueryException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── SpecificationTest ────────────────────────────────────────────────

final class SpecificationTest extends TestCase
{
    // ── Fixture specs ────────────────────────────────────────────────────

    private function alwaysTrue(): AbstractSpecification
    {
        return new class extends AbstractSpecification {
            public function isSatisfiedBy(Entity $entity): bool
            {
                return true;
            }
            public function toSqlFragment(): SqlFragment
            {
                return SqlFragment::of('1 = 1');
            }
        };
    }

    private function alwaysFalse(): AbstractSpecification
    {
        return new class extends AbstractSpecification {
            public function isSatisfiedBy(Entity $entity): bool
            {
                return false;
            }
            public function toSqlFragment(): SqlFragment
            {
                return SqlFragment::of('1 = 0');
            }
        };
    }

    private function statusActive(): AbstractSpecification
    {
        return new class extends AbstractSpecification {
            public function isSatisfiedBy(Entity $entity): bool
            {
                return true;
            }
            public function toSqlFragment(): SqlFragment
            {
                return SqlFragment::of('status = :s', ['s' => 'active']);
            }
        };
    }

    private function tenantAbc(): AbstractSpecification
    {
        return new class extends AbstractSpecification {
            public function isSatisfiedBy(Entity $entity): bool
            {
                return true;
            }
            public function toSqlFragment(): SqlFragment
            {
                return SqlFragment::of('tenant_id = :t', ['t' => 'abc']);
            }
        };
    }

    /** Its placeholder has the same name for each amount. */
    private function worthAtLeast(int $cents): AbstractSpecification
    {
        return new class ($cents) extends AbstractSpecification {
            public function __construct(private readonly int $cents) {}

            public function isSatisfiedBy(Entity $entity): bool
            {
                return true;
            }

            public function toSqlFragment(): SqlFragment
            {
                return SqlFragment::of('cents >= :cents', ['cents' => $this->cents]);
            }
        };
    }

    private function withoutCondition(): AbstractSpecification
    {
        return new class extends AbstractSpecification {
            public function isSatisfiedBy(Entity $entity): bool
            {
                return true;
            }
            public function toSqlFragment(): SqlFragment
            {
                return SqlFragment::empty();
            }
        };
    }

    private function entity(): Entity
    {
        return new class implements Entity {};
    }

    // ── AND ──────────────────────────────────────────────────────────────

    #[Test]
    public function andIsSatisfiedWhenBothTrue(): void
    {
        $spec = $this->alwaysTrue()->and($this->alwaysTrue());
        self::assertTrue($spec->isSatisfiedBy($this->entity()));
    }

    #[Test]
    public function andIsNotSatisfiedWhenRightFalse(): void
    {
        $spec = $this->alwaysTrue()->and($this->alwaysFalse());
        self::assertFalse($spec->isSatisfiedBy($this->entity()));
    }

    #[Test]
    public function andSqlFragment(): void
    {
        $frag = $this->statusActive()->and($this->tenantAbc())->toSqlFragment();
        self::assertSame('(status = :s) AND (tenant_id = :t)', $frag->sql);
        self::assertSame(['s' => 'active', 't' => 'abc'], $frag->bindings);
    }

    // ── OR ───────────────────────────────────────────────────────────────

    #[Test]
    public function orIsSatisfiedWhenOneTrue(): void
    {
        $spec = $this->alwaysFalse()->or($this->alwaysTrue());
        self::assertTrue($spec->isSatisfiedBy($this->entity()));
    }

    #[Test]
    public function orSqlFragment(): void
    {
        $frag = $this->statusActive()->or($this->tenantAbc())->toSqlFragment();
        self::assertSame('(status = :s) OR (tenant_id = :t)', $frag->sql);
    }

    /** Its side was dropped, so the query read only the rows of the other one, while isSatisfiedBy() accepts all. */
    #[Test]
    #[Group('fail-closed')]
    public function orWithASpecificationWithoutAConditionSelectsEveryRow(): void
    {
        $left  = $this->withoutCondition()->or($this->statusActive());
        $right = $this->statusActive()->or($this->withoutCondition());

        self::assertEquals([SqlFragment::empty(), SqlFragment::empty()], [$left->toSqlFragment(), $right->toSqlFragment()]);
        self::assertSame([true, true], [$left->isSatisfiedBy($this->entity()), $right->isSatisfiedBy($this->entity())]);
        self::assertSame('status = :s', $right->and($this->statusActive())->toSqlFragment()->sql);
        self::assertSame('1 = 0', $left->not()->toSqlFragment()->sql);
    }

    // ── NOT ──────────────────────────────────────────────────────────────

    #[Test]
    public function notInvertsTrue(): void
    {
        $spec = $this->alwaysTrue()->not();
        self::assertFalse($spec->isSatisfiedBy($this->entity()));
    }

    #[Test]
    public function notInvertsFalse(): void
    {
        $spec = $this->alwaysFalse()->not();
        self::assertTrue($spec->isSatisfiedBy($this->entity()));
    }

    #[Test]
    public function notSqlFragment(): void
    {
        $frag = $this->statusActive()->not()->toSqlFragment();
        self::assertSame('NOT (status = :s)', $frag->sql);
        self::assertSame(['s' => 'active'], $frag->bindings);
    }

    // ── Chaining ─────────────────────────────────────────────────────────

    #[Test]
    public function chainedComposition(): void
    {
        $spec = $this->statusActive()
            ->and($this->tenantAbc())
            ->not();

        $frag = $spec->toSqlFragment();
        self::assertSame('NOT ((status = :s) AND (tenant_id = :t))', $frag->sql);
    }

    /** Both conditions compared with the second value. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith(['and'])]
    #[TestWith(['or'])]
    public function oneNameForTwoValuesIsRefused(string $operator): void
    {
        $left  = $this->worthAtLeast(100);
        $right = $this->worthAtLeast(200)->not();

        try {
            ($operator === 'and' ? $left->and($right) : $left->or($right))->toSqlFragment();
            self::fail('The two values were accepted.');
        } catch (UnsafeQueryException $refused) {
            self::assertSame(UnsafeQueryRule::BindingCollision, $refused->rule);
        }
    }

    #[Test]
    public function oneNameForOneValueIsShared(): void
    {
        $frag = $this->worthAtLeast(100)->and($this->statusActive())->or($this->worthAtLeast(100)->not())->toSqlFragment();

        self::assertSame('((cents >= :cents) AND (status = :s)) OR (NOT (cents >= :cents))', $frag->sql);
        self::assertSame(['cents' => 100, 's' => 'active'], $frag->bindings);
    }
}
