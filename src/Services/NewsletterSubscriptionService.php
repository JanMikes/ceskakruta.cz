<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

readonly final class NewsletterSubscriptionService
{
    // Newsletters sent until the end of 2026 have links with the hash of the old web (32 characters, the current one has 64)
    private const OLD_LINKS_UNTIL = '2027-12-31';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        #[Autowire('%kernel.secret%')]
        private string $secret,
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

    /**
     * Signature of the address in the unsubscribe link, only the owner of the mailbox gets it.
     */
    public function unsubscribeHash(string $email): string
    {
        return hash_hmac('sha256', 'newsletter-unsubscribe ' . $email, $this->secret);
    }

    public function isUnsubscribeHashValid(string $email, string $hash): bool
    {
        if (hash_equals($this->unsubscribeHash($email), $hash)) {
            return true;
        }

        return $this->clock->now()->format('Y-m-d') <= self::OLD_LINKS_UNTIL && hash_equals(md5('unsubscribe' . $email . 'email'), $hash);
    }

    public function unsubscribe(string $email): void
    {
        $this->connection->update('newsletter', [
            'del_flag' => 1,
        ], [
            'email' => $email,
            'del_flag' => 0,
        ]);
    }
}
