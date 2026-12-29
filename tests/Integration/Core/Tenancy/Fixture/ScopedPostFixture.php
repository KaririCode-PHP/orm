<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\AggregateRoot;
use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\PostEvent;

/** A tenant's post with global labels: the pivot rows carry the tenant. */
#[ORM\Entity(table: 'wt_posts', rlsEnabled: true)]
final class ScopedPostFixture implements AggregateRoot
{
    /** @var list<LabelFixture> */
    #[ORM\Relation(type: ORM\Relation::MANY_TO_MANY, targetEntity: LabelFixture::class, pivotTable: 'wt_post_labels', pivotForeignKey: 'post_id', pivotRelatedKey: 'label_id')]
    public array $labels = [];

    /** @var list<DomainEvent> */
    private array $events = [];

    public function __construct(
        #[ORM\Id]
        public readonly string $id,
        #[ORM\Column]
        public string $tenantId,
        #[ORM\Column]
        public string $title,
    ) {}

    public function record(string $eventType): void
    {
        $this->events[] = new PostEvent($eventType);
    }

    #[\Override]
    public function drainDomainEvents(): array
    {
        $events       = $this->events;
        $this->events = [];

        return $events;
    }
}
