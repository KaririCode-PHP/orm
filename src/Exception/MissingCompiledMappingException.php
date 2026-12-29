<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * The entity is absent from the compiled metadata. Rebuild the deployment artifact.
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
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Exception\MissingCompiledMappingException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $metadata = MetadataRegistry::compiled([]);   // an artifact built without Order
 *
 * try {
 *     $metadata->get(Order::class);
 * } catch (MissingCompiledMappingException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::MissingCompiledMapping->value);
 * ```
 *
 * References: ADR-022.
 *
 * @api
 */
final class MissingCompiledMappingException extends RuntimeBase implements MappingException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::MissingCompiledMapping, message: $message);
    }

    public static function onLookup(): self
    {
        return new self('The entity is absent from the compiled metadata. Rebuild the deployment artifact.');
    }
}
