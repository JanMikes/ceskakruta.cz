<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Newsletter queue `actuality_newsletter` (PLAN §2.4, §2.5), unique on (email, actuality_id) → ON CONFLICT DO NOTHING.
 */
readonly final class ActualityNewsletterRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Every active subscriber, done on actuality create (old ManageActualityFormFactory).
     */
    public function enqueueActiveSubscribers(int $actualityId, int $adminId): int
    {
        return (int) $this->connection->executeStatement(
            <<<'SQL'
INSERT INTO actuality_newsletter (actuality_id, email, ins_dt, ins_process, ins_user_id)
SELECT CAST(:actuality_id AS integer), email, CAST(:now AS timestamp), 'admin', :admin_id
FROM newsletter
WHERE del_flag = 0 AND active_flag = 1 AND email IS NOT NULL
ORDER BY id
ON CONFLICT DO NOTHING
SQL,
            [
                'actuality_id' => $actualityId,
                'now' => date('Y-m-d H:i:s'),
                'admin_id' => (string) $adminId,
            ],
        );
    }

    /**
     * Old cron "fill missing": subscribers older than the latest actuality (highest id) not queued for it yet.
     * A deleted / inactive latest actuality is not filled (PLAN §6, Phase 1 review 6), nor one published before `$since`.
     */
    public function fillMissingForLatestActuality(int $limit, DateTimeImmutable $since): int
    {
        $latest = $this->connection
            ->executeQuery('SELECT id, ins_dt, active_flag, del_flag FROM actuality ORDER BY id DESC LIMIT 1')
            ->fetchAssociative();

        /** @var false|array{id: int, ins_dt: string, active_flag: int|string, del_flag: int|string} $latest */
        if ($latest === false || (int) $latest['active_flag'] !== 1 || (int) $latest['del_flag'] !== 0 || new DateTimeImmutable($latest['ins_dt']) < $since) {
            return 0;
        }

        return (int) $this->connection->executeStatement(
            <<<'SQL'
INSERT INTO actuality_newsletter (actuality_id, email, ins_dt, ins_process)
SELECT CAST(:actuality_id AS integer), n.email, CAST(:now AS timestamp), 'cron'
FROM (
    SELECT DISTINCT ON (email) id, email
    FROM newsletter
    WHERE del_flag = 0 AND active_flag = 1 AND email IS NOT NULL AND ins_dt < :actuality_ins_dt
    ORDER BY email, id
) n
WHERE NOT EXISTS (
    SELECT 1 FROM actuality_newsletter an WHERE an.actuality_id = :actuality_id AND an.email = n.email
)
ORDER BY n.id
LIMIT :limit
ON CONFLICT DO NOTHING
SQL,
            [
                'actuality_id' => $latest['id'],
                'actuality_ins_dt' => $latest['ins_dt'],
                'now' => date('Y-m-d H:i:s'),
                'limit' => $limit,
            ],
            ['limit' => ParameterType::INTEGER],
        );
    }

    public function markProcessed(int $id, string $process): void
    {
        $this->connection->update('actuality_newsletter', [
            'is_sent_flag' => 1,
            'upd_process' => $process,
        ], ['id' => $id]);
    }
}
