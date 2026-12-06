<?php

namespace ControleOnline\Healthcheck\Check;

/**
 * Runs "SELECT 1" on a Doctrine DBAL connection. Errors are reduced to "down" (no message is exposed).
 */
final class DbalConnectionCheck implements CheckInterface
{
    /** @param \Doctrine\DBAL\Connection $connection */
    public function __construct(private readonly object $connection, private readonly string $name = 'database', private readonly bool $critical = true)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function critical(): bool
    {
        return $this->critical;
    }

    public function check(): bool
    {
        return 1 === (int) $this->connection->fetchOne('SELECT 1');
    }
}
