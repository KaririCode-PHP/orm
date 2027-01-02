<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * New entities that refer to each other, or one that refers to itself: no
 * order of the INSERTs gives each the id it needs.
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
 * use KaririCode\ORM\Attribute\Relation;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
 * use KaririCode\ORM\Exception\CyclicDependencyException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * #[Entity(table: 'departments')]
 * final class Department implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Relation(type: Relation::BELONGS_TO, targetEntity: Employee::class)]
 *     public Employee $manager;
 * }
 * #[Entity(table: 'employees')]
 * final class Employee implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Relation(type: Relation::BELONGS_TO, targetEntity: Department::class)]
 *     public Department $department;
 * }
 *
 * [$department, $employee] = [new Department(), new Employee()];
 * [$department->manager, $employee->department] = [$employee, $department];
 * $inserts = [spl_object_id($department) => $department, spl_object_id($employee) => $employee];
 * $cascade = new RelationCascade(new MetadataRegistry(new AttributeReader()));
 *
 * try {
 *     $cascade->commitOrder($inserts);
 * } catch (CyclicDependencyException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::CyclicDependency->value);
 * ```
 *
 * References: ADR-022.
 *
 * @api
 */
final class CyclicDependencyException extends RuntimeBase implements MappingException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::CyclicDependency, message: $message);
    }

    public static function detected(): self
    {
        return new self('A cycle in the foreign key graph prevents a safe write order.');
    }
}
