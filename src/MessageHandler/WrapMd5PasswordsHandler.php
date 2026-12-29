<?php

declare(strict_types=1);

namespace CeskaKruta\Web\MessageHandler;

use CeskaKruta\Web\Message\WrapMd5Passwords;
use CeskaKruta\Web\Services\Security\PasswordHasher;
use CeskaKruta\Web\Value\WrappedPasswordsBatch;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Inactive and deleted accounts too.
 */
#[AsMessageHandler]
readonly final class WrapMd5PasswordsHandler
{
    public function __construct(
        private Connection $connection,
        private PasswordHasher $passwordHasher,
    ) {
    }

    public function __invoke(WrapMd5Passwords $message): WrappedPasswordsBatch
    {
        /** @var array<int, string> $passwords */
        $passwords = $this->connection->fetchAllKeyValue(
            'SELECT id, password FROM "user" WHERE id > :afterId AND password ~ :md5 ORDER BY id LIMIT ' . $message->limit,
            ['afterId' => $message->afterId, 'md5' => PasswordHasher::MD5_REGEX],
        );

        // Slow, so it is done before the first UPDATE: no account is locked meanwhile
        $wrapped = array_map($this->passwordHasher->wrapMd5(...), $passwords);

        $updated = 0;
        foreach ($wrapped as $id => $hash) {
            $updated += (int) $this->connection->executeStatement(
                'UPDATE "user" SET password = :new WHERE id = :id AND password = :old',
                ['new' => $hash, 'id' => $id, 'old' => $passwords[$id]],
            );
        }

        return new WrappedPasswordsBatch($updated, count($passwords) - $updated, array_key_last($passwords));
    }
}
