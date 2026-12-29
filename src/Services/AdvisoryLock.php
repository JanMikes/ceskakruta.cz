<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * PostgreSQL advisory lock of the database session: valid across containers and released also when the process dies.
 */
readonly final class AdvisoryLock
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Does not wait, false = somebody else has it.
     */
    public function acquire(string $name): bool
    {
        return $this->connection->fetchOne('SELECT pg_try_advisory_lock(:key)', ['key' => crc32($name)], ['key' => ParameterType::INTEGER]) === true;
    }

    /**
     * Waits for the others and holds the lock until the transaction ends.
     */
    public function acquireForTransaction(string $name): void
    {
        $this->connection->fetchOne('SELECT pg_advisory_xact_lock(:key)', ['key' => crc32($name)], ['key' => ParameterType::INTEGER]);
    }

    public function release(string $name): void
    {
        $this->connection->fetchOne('SELECT pg_advisory_unlock(:key)', ['key' => crc32($name)], ['key' => ParameterType::INTEGER]);
    }
}
