<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Outbox;

use KaririCode\ORM\Contract\DomainEvent;

/**
 * Compares the immutable database-facing identity of an outbox event.
 *
 * Object member order in JSON is immaterial; array order and scalar types
 * are preserved. Database JSON column formatting is not part of identity.
 *
 * Preconditions: the payload is the JSON representation of the immutable domain event.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: two encodings of the same JSON object compare equal on replay.
 * References: ADR-002; SPEC-001 §4.1.
 *
 * @internal
 */
final class OutboxEnvelope
{
    public static function payload(DomainEvent $event): string
    {
        return json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function stagingKey(DomainEvent $event): string
    {
        $identity = [$event->eventId, $event->eventType, self::canonical(self::payload($event))];

        return 'orm.outbox:' . hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    public static function equivalent(string $first, string $second): bool
    {
        return $first === $second || self::canonical($first) === self::canonical($second);
    }

    private static function canonical(string $payload): string
    {
        return json_encode(
            self::ordered(json_decode($payload, flags: JSON_THROW_ON_ERROR)),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
    }

    private static function ordered(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object) array_map(self::ordered(...), $fields);
        }
        if (is_array($value)) {
            return array_map(self::ordered(...), $value);
        }

        return $value;
    }
}
