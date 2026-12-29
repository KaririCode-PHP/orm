<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * Constructor hydration requires a final readonly entity with public promoted columns and an assigned id.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\MapPromoted;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\OrmCode;
 * use KaririCode\ORM\Exception\UnsafeConstructorMappingException;
 *
 * #[Entity(table: 'customers'), MapPromoted(throughConstructor: true)]
 * final class Customer implements EntityContract   // the class must also be readonly
 * {
 *     public function __construct(#[Id] public readonly int $id, public readonly string $name) {}
 * }
 *
 * try {
 *     (new AttributeReader())->read(Customer::class);
 * } catch (UnsafeConstructorMappingException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::UnsafeConstructorMapping->value);
 * ```
 *
 * References: ADR-022.
 *
 * @api
 */
final class UnsafeConstructorMappingException extends RuntimeBase implements MappingException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::UnsafeConstructorMapping, message: $message);
    }

    public static function unsupported(): self
    {
        return new self('Constructor hydration requires a final readonly entity with public promoted columns and an assigned id.');
    }
}
