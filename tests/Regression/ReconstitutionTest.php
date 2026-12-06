<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeRegistry;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Tenancy\InMemoryContextStorage;
use KaririCode\ORM\Tenancy\TenantContext;
use PHPUnit\Framework\TestCase;

#[ORM\Entity(table: 'members')]
final class MemberFixture implements Entity
{
    #[ORM\Id]
    public readonly string $id;

    /** Validates on CREATE; reconstitution must not re-run it (Spec §9.2, E-041). */
    #[ORM\Column]
    public string $email {
        set {
            if (!str_contains($value, '@')) {
                throw new \InvalidArgumentException('invalid email');
            }
            $this->email = $value;
        }
    }

    /** Virtual: no backing store; the hydrator must skip it. */
    #[ORM\Column(name: 'email_upper')]
    public string $emailUpper {
        get => strtoupper($this->email);
    }
}

final class ReconstitutionTest extends TestCase
{
    public function testHydrationBypassesSetHooksAndSkipsVirtualProperties(): void
    {
        $metadata = (new AttributeReader())->read(MemberFixture::class);
        $member   = (new ReadonlyHydrator(new TypeRegistry()))->hydrate(
            $metadata,
            ['id' => 'm1', 'email' => 'legacy-without-at', 'email_upper' => 'IGNORED'],
        );

        self::assertInstanceOf(MemberFixture::class, $member);
        self::assertSame('legacy-without-at', $member->email);   // stored before the rule existed
        self::assertSame('LEGACY-WITHOUT-AT', $member->emailUpper);
    }

    public function testTenantContextsDoNotShareStateAndClearKeepsOtherSlots(): void
    {
        $storage = new InMemoryContextStorage();
        $other   = new \ArrayObject(['trace' => 'abc']);
        $storage->store(\ArrayObject::class, $other);

        $a = new TenantContext($storage);
        $b = new TenantContext(new InMemoryContextStorage());
        $a->set('t1');

        self::assertSame('t1', $a->current());
        self::assertNull($b->current());

        $a->clear();
        self::assertNull($a->current());
        self::assertSame($other, $storage->find(\ArrayObject::class));
    }
}
