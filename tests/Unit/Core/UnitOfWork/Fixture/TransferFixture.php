<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A reference for each way that a foreign key can be mapped. */
#[ORM\Entity(table: 'transfers')]
final class TransferFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: AccountFixture::class, foreignKey: 'account_number')]
    public ?AccountFixture $account = null;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: AccountFixture::class, foreignKey: 'payee_alias', ownerKey: 'alias')]
    public ?AccountFixture $payee = null;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: GeneratedKeyFixture::class, foreignKey: 'approver_id')]
    public ?GeneratedKeyFixture $approver = null;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: GeneratedKeyFixture::class, foreignKey: 'batch_id')]
    public ?GeneratedKeyFixture $batch = null;

    /** It can be inserted a second time, with another id. */
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: DefaultIdFixture::class, foreignKey: 'reviewer_id')]
    public ?DefaultIdFixture $reviewer = null;

    /** Its key has no property. */
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: GeneratedKeyFixture::class, foreignKey: 'origin_id')]
    public ?GeneratedKeyFixture $origin = null;

    /** Its id has two columns, which no key takes. */
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: OrderLineFixture::class, foreignKey: 'line_id')]
    public ?OrderLineFixture $line = null;

    #[ORM\Column(name: 'payee_alias')]
    public ?string $payeeAlias = null;

    /** Text, as a driver may return a BIGINT. */
    #[ORM\Column(name: 'approver_id')]
    public ?string $approverId = null;

    #[ORM\Column(name: 'reviewer_id')]
    public ?int $reviewerId = null;

    /** Written by the INSERT alone. */
    #[ORM\Column(name: 'batch_id', updatable: false)]
    public int|string|null $batchId = null;

    #[ORM\Column(name: 'line_id')]
    public ?int $lineId = null;

    public function __construct(
        #[ORM\Column(name: 'account_number')]
        public readonly ?AccountNumber $accountNumber = null,
    ) {}
}
