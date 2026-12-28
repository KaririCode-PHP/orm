<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Outbox;

use KaririCode\ORM\Core\Connection\TransactionRollback;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Exception\InvalidRelayAttemptsException;
use KaririCode\ORM\Exception\OutboxRowChangedException;
use KaririCode\ORM\Exception\UnsupportedLockException;
use Psr\Clock\ClockInterface;

/**
 * Delivers one due event under a row lock. Delivery is at least once.
 *
 * Preconditions: install the relay columns, use a dedicated connection and
 * deduplicate by event_id at the destination. Bound the publisher timeout.
 * Thread-safety: one instance per worker. Other workers skip locked rows.
 * Side effects: publication and one committed state transition per poll. A
 * publisher that fails, with an Exception or an Error, costs the event one
 * attempt and a backoff; an Error is thrown again after that commit, so a
 * broken publisher neither loops on one event nor goes unnoticed.
 *
 * Example:
 *
 * ```php
 * // illustrative: needs a PostgreSQL or MySQL server, because it locks the row with SKIP LOCKED
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Outbox\OutboxDelivery;
 * use KaririCode\ORM\Core\Outbox\OutboxRelay;
 *
 * $db = new Connection(new ConnectionConfig($dsn, $user, $password));
 * $relay = new OutboxRelay($db, maxAttempts: 5);
 *
 * $publish = function (string $eventId, string $eventType, string $payload) use ($broker): void {
 *     $broker->publish($eventType, $payload, key: $eventId);   // your broker client
 * };
 * while ($relay->poll($publish) !== OutboxDelivery::Idle) {
 * }
 * ```
 *
 * References: ADR-002, ADR-024, transactional outbox pattern.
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
            throw InvalidRelayAttemptsException::outOfRange();
        }
    }

    /**
     * The publisher throws on failure. A failure of the database rolls back;
     * a commit failure propagates, and the event stays pending.
     *
     * @param \Closure(string, string, string): void $publish event id, event type, JSON
     */
    public function poll(\Closure $publish): OutboxDelivery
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
            [$outcome, $failure] = $row === null ? [OutboxDelivery::Idle, null] : $this->deliver($row, $publish);
            $this->db->commit();
        } catch (\Throwable $error) {
            TransactionRollback::afterFailure($this->db, $error);
            throw $error;
        }

        // The attempt is recorded; a programming error of the publisher surfaces.
        if ($failure instanceof \Error) {
            throw $failure;
        }

        return $outcome;
    }

    /**
     * @param array<string, mixed> $row
     * @param \Closure(string, string, string): void $publish
     *
     * @return array{OutboxDelivery, ?\Throwable}
     */
    private function deliver(array $row, \Closure $publish): array
    {
        $id = ScalarValue::string($row['event_id'], 'event_id');
        $type = ScalarValue::string($row['event_type'], 'event_type');
        $payload = ScalarValue::string($row['payload'], 'payload');
        $attempt = 1 + (int) ScalarValue::scalar($row['attempts'], 'attempts');
        $state = OutboxDelivery::Published;
        $available = 0;
        $failure = null;

        try {
            $publish($id, $type, $payload);
        } catch (\Throwable $error) {
            $failure = $error;
            $state = $attempt >= $this->maxAttempts ? OutboxDelivery::Dead : OutboxDelivery::Retry;
            $available = $this->clock->now()->getTimestamp() + min(3600, 1 << min(12, $attempt - 1));
        }

        $affected = $this->db->execute(
            'UPDATE orm_outbox SET delivery_state = :state, attempts = :attempt, available_at = :due WHERE event_id = :id',
            ['state' => self::column($state), 'attempt' => $attempt, 'due' => $available, 'id' => $id],
        );
        if ($affected !== 1) {
            throw OutboxRowChangedException::underLock();
        }

        return [$state, $failure];
    }

    /** The delivery_state stored for an outcome: a retry waits as pending. */
    private static function column(OutboxDelivery $state): string
    {
        return match ($state) {
            OutboxDelivery::Published => 'published',
            OutboxDelivery::Dead => 'dead',
            OutboxDelivery::Retry, OutboxDelivery::Idle => 'pending',
        };
    }
}
