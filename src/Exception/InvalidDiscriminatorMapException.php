<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── InvalidDiscriminatorMapException ─────────────────────────────────

/**
 * A discriminator map whose entry names a class outside the hierarchy, or
 * that misses a concrete class.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5206 (OrmCode::InvalidDiscriminatorMap).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Discriminator;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\InvalidDiscriminatorMapException;
 *
 * final class Refund implements EntityContract {}
 *
 * #[Entity(table: 'payments')]
 * #[Discriminator(column: 'kind', map: ['refund' => Refund::class])]   // not a Payment
 * abstract class Payment implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * try {
 *     (new AttributeReader())->read(Payment::class);
 * } catch (InvalidDiscriminatorMapException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->key === 'refund');
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InvalidDiscriminatorMapException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The discriminator map key that breaks the rule. */
    public private(set) string $key = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidDiscriminatorMap, message: $message, previous: $previous);
    }

    public static function atKey(string $class, string $key): self
    {
        $failure = new self("The discriminator map of {$class} is invalid at '{$key}': each entry names the root or one of its subclasses, and each concrete class of the hierarchy has one.");
        $failure->class = $class;
        $failure->key = $key;

        return $failure;
    }
}
