<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Query;

use CeskaKruta\Web\Value\RecurringOrder\RecurringOrderCandidate;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

readonly final class GetRecurringOrderCandidates
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * All recurring orders with their customers in one query, never ordered first, then the oldest.
     *
     * E-mails are not unique and the oldest active account with the e-mail is the one that is used (see UserProvider).
     *
     * @return list<RecurringOrderCandidate>
     */
    public function all(): array
    {
        $rows = $this->connection
            ->executeQuery(<<<'SQL'
WITH account AS (
    SELECT DISTINCT ON (email) email, preferred_place_id,
        (name IS NOT NULL AND phone IS NOT NULL AND delivery_street IS NOT NULL
            AND delivery_city IS NOT NULL AND delivery_zip IS NOT NULL) AS has_delivery_address
    FROM "user"
    WHERE active_flag = 1 AND del_flag = 0
    ORDER BY email, id
)
SELECT ro.id, ro.user_id, ro.day_of_week, ro.last_ordered_at,
    account.email, account.preferred_place_id, COALESCE(account.has_delivery_address, FALSE) AS has_delivery_address
FROM recurring_order ro
LEFT JOIN "user" u ON u.id = ro.user_id AND u.active_flag = 1 AND u.del_flag = 0
LEFT JOIN account ON account.email = u.email
ORDER BY ro.last_ordered_at NULLS FIRST, ro.id
SQL)
            ->fetchAllAssociative();

        return array_map(static function (array $row): RecurringOrderCandidate {
            /** @var array{id: string, user_id: int, day_of_week: int, last_ordered_at: null|string, email: null|string, preferred_place_id: null|int, has_delivery_address: bool} $row */

            return new RecurringOrderCandidate(
                id: $row['id'],
                userId: $row['user_id'],
                dayOfWeek: $row['day_of_week'],
                lastOrderedAt: $row['last_ordered_at'] !== null ? new DateTimeImmutable($row['last_ordered_at']) : null,
                email: $row['email'],
                preferredPlaceId: $row['preferred_place_id'],
                hasDeliveryAddress: $row['has_delivery_address'],
            );
        }, $rows);
    }
}
