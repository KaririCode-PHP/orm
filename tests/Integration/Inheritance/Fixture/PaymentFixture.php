<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/**
 * The root of a single-table hierarchy: every payment is a row of payments,
 * its class in kind. Its soft delete and cache region are its subclasses'.
 */
#[ORM\Entity(table: 'payments')]
#[ORM\SoftDeletable(column: 'deleted_at')]
#[ORM\Cacheable]
#[ORM\Auditable(table: 'payment_audit')]
#[ORM\Discriminator(column: 'kind', map: ['card' => CardPaymentFixture::class, 'pix' => PixPaymentFixture::class, 'pix_instant' => InstantPixPaymentFixture::class])]
abstract class PaymentFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    /** Private, but not mapped: its attribute is not the ORM's, so the subclasses may ignore it. */
    #[NoteFixture]
    private string $note = 'unmapped';

    public function __construct(
        #[ORM\Column]
        public int $amount,
        #[ORM\Column(name: 'customer_id', nullable: true)]
        public ?int $customerId = null,
    ) {}

    public function note(): string
    {
        return $this->note;
    }
}
