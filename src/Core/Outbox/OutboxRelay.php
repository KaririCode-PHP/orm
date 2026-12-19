<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Outbox;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Exception\UnsafeQueryException;
use KaririCode\ORM\Exception\UnsupportedLockException;
use Psr\Clock\ClockInterface;

/**
 * Delivers one due event under a row lock. Delivery is at least once.
 *
 * Preconditions: install the relay columns, use a dedicated connection and
 * deduplicate by event_id at the destination. Bound the publisher timeout.
 * Thread-safety: one instance per worker. Other workers skip locked rows.
 * Side effects: publication and one committed state transition per poll.
 * Example: `$relay->poll($publish);`
 * References: ADR-002, transactional outbox pattern.
 *
 * @api
 */
final readonly class OutboxRelay
{
    public function __construct(
        private DatabaseConnection $db,
        private ClockInterface $clock = new UtcClock(),
        private int $maxAttempts = 8,
    ) {
        if ($maxAttempts < 1 || $maxAttempts > 100) {
            throw UnsafeQueryException::rejected();
        }
    }

    /**
     * The publisher throws on failure. An unexpected Error rolls back.
     * Returns idle, published, retry or dead. Commit failure propagates.
     *
     * @param \Closure(string, string, string): void $publish event id, event type, JSON
     */
    public function poll(\Closure $publish): string
    {
        if ($this->db->inTransaction() || !in_array(needle: $this->db->driverName(), haystack: ['pgsql', 'mysql'], strict: true)) {
            throw UnsupportedLockException::onDriver();
        }
        $this->db->beginTransaction();
        try {
            // A filesort can lock the entire candidate set on InnoDB.
            $index = $this->db->driverName() === 'mysql' ? ' FORCE INDEX (orm_outbox_due)' : '';
            $row = $this->db->fetchOne(
                "SELECT event_id, event_type, payload, attempts FROM orm_outbox{$index} "
                . "WHERE delivery_state = 'pending' AND available_at <= :now "
                . 'ORDER BY available_at, occurred_at, event_id LIMIT 1 FOR UPDATE SKIP LOCKED',
                ['now' => $this->clock->now()->getTimestamp()],
            );
            $outcome = $row === null ? 'idle' : $this->deliver($row, $publish);
            $this->db->commit();

            return $outcome;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param \Closure(string, string, string): void $publish
     */
    private function deliver(array $row, \Closure $publish): string
    {
        $id = ScalarValue::string($row['event_id'], 'event_id');
        $type = ScalarValue::string($row['event_type'], 'event_type');
        $payload = ScalarValue::string($row['payload'], 'payload');
        $attempt = 1 + (int) ScalarValue::scalar($row['attempts'], 'attempts');
        $state = 'published';
        $available = 0;
        try {
            $publish($id, $type, $payload);
        } catch (\Exception) {
            $state = $attempt >= $this->maxAttempts ? 'dead' : 'pending';
            $available = $this->clock->now()->getTimestamp() + min(3600, 1 << min(12, $attempt - 1));
        }

        $affected = $this->db->execute(
            'UPDATE orm_outbox SET delivery_state = :state, attempts = :attempt, available_at = :due WHERE event_id = :id',
            ['state' => $state, 'attempt' => $attempt, 'due' => $available, 'id' => $id],
        );
        if ($affected !== 1) {
            throw UnsafeQueryException::rejected();
        }

        return $state === 'pending' ? 'retry' : $state;
    }
}
