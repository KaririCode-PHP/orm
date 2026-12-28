<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ContainerException as ContainerBase;

// ── ServiceBindingException ──────────────────────────────────────────

/**
 * A container wired by OrmServiceProvider resolved one of the ORM's
 * services, or a service the ORM reads from it, to a value of the wrong
 * type.
 *
 * Family ContainerFailure; code 5361.
 *
 * Preconditions: the message names the service id, a class or interface
 * name from the wiring, never a value.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Contract\DI\BindableContainer;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Exception\ServiceBindingException;
 * use KaririCode\ORM\Provider\OrmServiceProvider;
 *
 * $container = new class implements BindableContainer {
 *     private array $bindings = [];
 *     public function get(string $id): mixed { return ($this->bindings[$id])(); }
 *     public function has(string $id): bool { return isset($this->bindings[$id]); }
 *     public function bind(
 *         string $abstract, callable|string|null $concrete, bool $singleton = false,
 *     ): void
 *     {
 *         $this->bindings[$abstract] = $concrete;
 *     }
 *     public function instance(string $abstract, mixed $value): void {}
 * };
 * // The closure must return a ConnectionConfig, not a DSN
 * (new OrmServiceProvider(static fn () => 'sqlite::memory:'))->register($container);
 *
 * try {
 *     $container->get(Connection::class);
 * } catch (ServiceBindingException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->id === ConnectionConfig::class);
 * ```
 *
 * References: ADR-019, ADR-020; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @since 5.0.0
 *
 * @api
 */
final class ServiceBindingException extends ContainerBase implements OrmException
{
    /** The identifier of the entity. */
    public private(set) string $id = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidBinding, message: $message, previous: $previous);
    }

    public static function invalidBinding(string $id): self
    {
        $failure = new self("The container resolves {$id} to a value that is not an instance of it.");
        $failure->id = $id;

        return $failure;
    }
}
