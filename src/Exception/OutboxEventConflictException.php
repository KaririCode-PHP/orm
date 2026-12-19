<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConflictException as ConflictBase;

/**
 * An outbox identifier cannot be confirmed to designate the submitted event.
 *
 * Family Conflict; code 5240.
 *
 * Preconditions: an existing ID must have the same event type and JSON payload.
 * Thread-safety: immutable once built.
 * Side effects: none; deliberately exposes neither the ID nor either payload.
 * Example: replaying an event ID with different order data fails the flush.
 * References: ADR-002, ADR-022, ADR-025; SPEC-001 §4.1.
 *
 * @api
 */
final class OutboxEventConflictException extends ConflictBase implements OrmException
{
    private function __construct()
    {
        parent::__construct(errorCode: OrmCode::OutboxEventConflict, message: 'Outbox event identity conflicts with the stored event.');
    }

    public static function identityMismatch(): self
    {
        return new self();
    }
}
