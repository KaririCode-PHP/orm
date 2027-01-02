<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Migration\Migration;

/** A migration without DDL: up() and down() only note that they ran, so it runs the same way on every engine. */
final readonly class MigrationFixture implements Migration
{
    /** @param \ArrayObject<int, string> $ran what ran, in order */
    public function __construct(private string $version, private \ArrayObject $ran) {}

    #[\Override]
    public function version(): string
    {
        return $this->version;
    }

    #[\Override]
    public function description(): string
    {
        return "Note {$this->version}";
    }

    #[\Override]
    public function up(DatabaseConnection $connection): void
    {
        $this->ran->append("up {$this->version}");
    }

    #[\Override]
    public function down(DatabaseConnection $connection): void
    {
        $this->ran->append("down {$this->version}");
    }
}
