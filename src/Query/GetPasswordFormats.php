<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Query;

use CeskaKruta\Web\Services\Security\PasswordHasher;
use CeskaKruta\Web\Value\PasswordFormats;
use Doctrine\DBAL\Connection;

readonly final class GetPasswordFormats
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function count(): PasswordFormats
    {
        /** @var array{all: int, md5: int, wrapped: int, bcrypt: int} $row */
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS "all",
                    COUNT(*) FILTER (WHERE password ~ :md5) AS md5,
                    COUNT(*) FILTER (WHERE starts_with(password, :wrapped)) AS wrapped,
                    COUNT(*) FILTER (WHERE starts_with(password, :bcrypt)) AS bcrypt
                FROM "user"',
            ['md5' => PasswordHasher::MD5_REGEX, 'wrapped' => PasswordHasher::WRAPPED_MD5_PREFIX, 'bcrypt' => '$2y$'],
        );

        return new PasswordFormats($row['md5'], $row['wrapped'], $row['bcrypt'], $row['all'] - $row['md5'] - $row['wrapped'] - $row['bcrypt']);
    }
}
