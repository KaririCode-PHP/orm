<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Specification;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Specification\AbstractSpecification;
use PHPUnit\Framework\Attributes\Test;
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
}
