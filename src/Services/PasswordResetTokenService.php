<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use CeskaKruta\Web\Exceptions\InvalidResetPasswordToken;
use Doctrine\DBAL\Connection;

readonly final class PasswordResetTokenService
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function isTokenValid(string $token): bool
    {
        try {
            $this->getTokenUserId($token);

            return true;
        } catch (InvalidResetPasswordToken) {
            return false;
        }
    }

    public function create(int $userId): string
    {
        $bytes = random_bytes(30);
        $token = substr(bin2hex($bytes), 0, 30);

        $now = new \DateTimeImmutable();
        $validUntil = new \DateTimeImmutable('+12 hours');

        $this->connection->insert('password_reset_token', [
            'user_id' => $userId,
            'token' => $token,
            'valid_until' => $validUntil->format('Y-m-d H:i:s'),
            'ins_dt' => $now->format('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    /**
     * @throws InvalidResetPasswordToken
     */
    public function getTokenUserId(string $token): int
    {
        $now = new \DateTimeImmutable();

        /** @var array<array{user_id: int}> $tokens */
        $tokens = $this->connection
            ->executeQuery('SELECT * FROM password_reset_token WHERE active_flag = 1 AND del_flag = 0 AND token COLLATE "ci_ai" = :token AND valid_until >= :now ORDER BY id', [
                'token' => $token,
                'now' => $now->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        if (count($tokens) > 0) {
            return $tokens[0]['user_id'];
        }

        throw new InvalidResetPasswordToken();
    }

    public function useToken(string $token): void
    {
        $this->connection->executeStatement(
            'UPDATE password_reset_token SET active_flag = 0 WHERE token COLLATE "ci_ai" = :token',
            ['token' => $token],
        );
    }
}
