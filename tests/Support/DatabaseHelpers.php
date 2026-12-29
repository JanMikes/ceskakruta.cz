<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Support;

use CeskaKruta\Web\Services\Security\PasswordHasher;
use Doctrine\DBAL\Connection;

/**
 * Arrange/assert helpers working directly with the test database, for functional tests (kernel test cases).
 */
trait DatabaseHelpers
{
    protected function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * Inserts a row directly (arrange step), `ins_dt` defaults to now. Returns the id.
     *
     * @param array<string, scalar|null> $row
     */
    protected function insert(string $table, array $row): int
    {
        $row += ['ins_dt' => date('Y-m-d H:i:s')];

        $quoted = [];
        foreach ($row as $column => $value) {
            $quoted['"' . $column . '"'] = is_bool($value) ? (int) $value : $value;
        }

        $this->connection()->insert('"' . $table . '"', $quoted);

        // With an own id no sequence is used, so there is no last generated value
        return is_int($row['id'] ?? null) ? $row['id'] : (int) $this->connection()->lastInsertId();
    }

    /**
     * @return array<string, mixed>
     */
    protected function fetchRow(string $table, int $id): array
    {
        $row = $this->connection()->fetchAssociative(sprintf('SELECT * FROM "%s" WHERE id = :id', $table), ['id' => $id]);
        self::assertIsArray($row, sprintf('Row %s#%d not found.', $table, $id));

        return $row;
    }

    /**
     * Single column of a row as int (null stays null), e.g. `active_flag`, `order`.
     */
    protected function fetchColumnInt(string $table, int $id, string $column): null|int
    {
        $value = $this->fetchRow($table, $id)[$column] ?? null;

        if ($value === null) {
            return null;
        }

        self::assertIsNumeric($value);

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function fetchInt(string $sql, array $params = []): int
    {
        $value = $this->connection()->fetchOne($sql, $params);
        self::assertIsNumeric($value);

        return (int) $value;
    }

    /**
     * A new password is stored as bcrypt of the password itself.
     */
    protected function assertNewPassword(string $password, int $userId): void
    {
        $hash = $this->fetchRow('user', $userId)['password'];
        self::assertIsString($hash);
        self::assertStringStartsWith('$2y$', $hash);
        self::assertTrue(self::getContainer()->get(PasswordHasher::class)->verify($hash, $password));
    }

    protected function lastInsertedId(string $table): int
    {
        return $this->fetchInt(sprintf('SELECT MAX(id) FROM "%s"', $table));
    }
}
