<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection\Fixture;

/** A PDOException with the SQLSTATE and the driver code that a server gives. */
final class FailedStatement extends \PDOException
{
    public function __construct(string $sqlState, int $driverCode, string $message)
    {
        parent::__construct("SQLSTATE[{$sqlState}]: {$message}");
        $this->code      = $sqlState;
        $this->errorInfo = [$sqlState, $driverCode, $message];
    }
}
