<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Outbox;

/**
 * What one OutboxRelay::poll() did with the next due event.
 *
 * Preconditions: none.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: `if ($relay->poll($publish) === OutboxDelivery::Idle) { sleep(1); }`
 * References: ADR-024.
 *
 * @api
 */
enum OutboxDelivery
{
    /** No event was due. */
    case Idle;

    /** The publisher returned; the event is acknowledged. */
    case Published;

    /** The publisher failed; the event waits for its next attempt. */
    case Retry;

    /** The publisher failed on the last attempt; the event is kept as dead. */
    case Dead;
}
