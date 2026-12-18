<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Tenancy\InMemoryContextStorage;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReconstitutionTest extends TestCase
{
    #[Test]
    public function hydrationBypassesSetHooksAndSkipsVirtualProperties(): void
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

    #[Test]
    public function tenantContextsDoNotShareStateAndClearKeepsOtherSlots(): void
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
