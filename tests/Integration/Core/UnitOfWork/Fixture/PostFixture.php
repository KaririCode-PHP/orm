<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Core\Behavior\Timestampable;
use KaririCode\ORM\Contract\AggregateRoot;
use KaririCode\ORM\Contract\DomainEvent;

// ── PostFixture ──────────────────────────────────────────────────────

/**
 * An aggregate with every flush concern at once: a database-generated id,
 * a version, timestamps, soft delete cascading to its loaded comments
 * (to-many and to-one), lifecycle callbacks and domain events.
 */
#[ORM\Entity(table: 'posts')]
#[ORM\SoftDeletable(column: 'deleted_at', cascade: ['comments', 'pinned'])]
#[Timestampable]
final class PostFixture implements AggregateRoot
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Version]
    public int $version = 0;

    #[ORM\Column(name: 'created_at', nullable: true)]
    public ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(name: 'updated_at', nullable: true)]
    public ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    /** @var list<string> the lifecycle callbacks run on this instance, in order; not mapped */
    public array $calls = [];

    /** @var list<CommentFixture> the comments loaded with the post; not mapped */
    public array $comments = [];

    /** The pinned comment, when loaded (a to-one relation); not mapped */
    public ?CommentFixture $pinned = null;

    /** @var list<DomainEvent> */
    private array $events = [];

    public function __construct(
        #[ORM\Column]
        public string $title,
        #[ORM\Column]
        public string $status,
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

    #[ORM\PrePersist]
    public function beforeInsert(): void
    {
        $this->calls[] = 'prePersist';
    }

    #[ORM\PostPersist]
    public function afterInsert(): void
    {
        $this->calls[] = 'postPersist';
    }

    #[ORM\PreUpdate]
    public function beforeUpdate(): void
    {
        $this->calls[] = 'preUpdate';
    }

    #[ORM\PostUpdate]
    public function afterUpdate(): void
    {
        $this->calls[] = 'postUpdate';
    }

    #[ORM\PreRemove]
    public function beforeRemove(): void
    {
        $this->calls[] = 'preRemove';
    }

    #[ORM\PostRemove]
    public function afterRemove(): void
    {
        $this->calls[] = 'postRemove';
    }
}
