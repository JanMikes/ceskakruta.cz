<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use Doctrine\DBAL\Connection;

readonly final class NewsletterSubscriptionService
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function isSubscribed(string $email): bool
    {
        $rows = $this->connection
            ->executeQuery(
                'SELECT * FROM newsletter WHERE active_flag = 1 AND del_flag = 0 AND email = :email',
                ['email' => $email],
            )
            ->fetchAllAssociative();

        return count($rows) > 0;
    }

    public function subscribe(string $email): void
    {
        $now = new \DateTimeImmutable();

        $this->connection->insert('newsletter', [
            'email' => $email,
            'ins_dt' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    public function isUnsubscribeHashValid(string $email, string $hash): bool
    {
        return md5('unsubscribe' . $email . 'email') === $hash;
    }

    /**
     * @return int number of unsubscribed rows, 0 = not subscribed or unsubscribed before
     */
    public function unsubscribe(string $email): int
    {
        return (int) $this->connection->update('newsletter', [
            'del_flag' => 1,
        ], [
            'email' => $email,
            'del_flag' => 0,
        ]);
    }
}
