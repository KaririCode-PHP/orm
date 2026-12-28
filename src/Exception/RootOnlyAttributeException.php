<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── RootOnlyAttributeException ───────────────────────────────────────

/**
 * An attribute that only the root of a single-table hierarchy may declare, on
 * a subclass.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5351 (OrmCode::RootOnlyAttribute).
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
 * use KaririCode\ORM\Exception\RootOnlyAttributeException;
 *
 * #[Entity(table: 'payments')]
 * #[Discriminator(column: 'kind', map: ['pix' => PixPayment::class])]
 * abstract class Payment implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 * #[Entity(table: 'pix_payments')]
 * final class PixPayment extends Payment {}
 *
 * try {
 *     (new AttributeReader())->read(PixPayment::class);
 * } catch (RootOnlyAttributeException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->attribute === 'Entity');
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class RootOnlyAttributeException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The attribute only the root of the hierarchy may declare. */
    public private(set) string $attribute = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::RootOnlyAttribute, message: $message, previous: $previous);
    }

    public static function declaredBy(string $class, string $attribute): self
    {
        $failure = new self("{$class} declares #[{$attribute}], which only the root of its single-table hierarchy may declare.");
        $failure->class = $class;
        $failure->attribute = $attribute;

        return $failure;
    }
}
