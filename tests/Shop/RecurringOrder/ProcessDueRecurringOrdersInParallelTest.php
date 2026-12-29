<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\RecurringOrder;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Two real processes and committed data: the other tests share one connection and one never committed transaction, so they
 * can prove neither the lock nor that every order has its own transaction. Time can not be frozen in another process, the
 * deadline is therefore an hour ago.
 */
final class ProcessDueRecurringOrdersInParallelTest extends TestCase
{
    private const PLACE = 20; // CeskaKrutaDelivery::DELIVERY_PLACE_ID
    private const MEAT = 100;

    private \PDO $pdo;

    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        $this->pdo = $this->connect();

        $deadline = new \DateTimeImmutable('-1 hour');
        $dayOfWeek = (int) $deadline->modify('+3 days')->format('N');
        $this->pdo->prepare(sprintf(
            'INSERT INTO place (id, name, title, force_delivery_address, force_packing, allow_order_day_%1$d_days_before, allow_order_day_%1$d_time, ins_dt)
                VALUES (?, \'Rozvoz\', \'Rozvoz\', 1, 0, 3, ?, NOW())',
            $dayOfWeek,
        ))->execute([self::PLACE, $deadline->format('H:i:s')]);

        foreach ([1, 2] as $i) {
            $userId = (int) $this->fetch(
                'INSERT INTO "user" (name, email, password, phone, preferred_place_id, delivery_street, delivery_city, delivery_zip, ins_dt)
                    VALUES (\'Paralelní\', ?, \'x\', \'+420600111222\', ?, \'Hlavní 1\', \'Ostrava\', \'70030\', NOW()) RETURNING id',
                ['paralelni' . $i . '@recurring.test', self::PLACE],
            );
            // The first user is never ordered = processed first
            $orderId = $this->fetch('INSERT INTO recurring_order (id, user_id, day_of_week, last_ordered_at) VALUES (gen_random_uuid(), ?, ?, ?) RETURNING id', [$userId, $dayOfWeek, $i === 1 ? null : '2020-01-01']);
            $this->pdo->prepare('INSERT INTO recurring_order_item (id, order_id, product_id, packages, other_package_size_amount, note, is_sliced, is_packed)
                VALUES (gen_random_uuid(), ?, ?, \'[]\', 1, \'\', FALSE, FALSE)')->execute([$orderId, self::MEAT]);
            $this->userIds[] = $userId;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $userId) {
            $this->pdo->prepare('DELETE FROM order_item WHERE order_id IN (SELECT id FROM "order" WHERE user_id = ?)')->execute([$userId]);
            $this->pdo->prepare('DELETE FROM "order" WHERE user_id = ?')->execute([$userId]);
            $this->pdo->prepare('DELETE FROM recurring_order WHERE user_id = ?')->execute([$userId]);
            $this->pdo->prepare('DELETE FROM "user" WHERE id = ?')->execute([$userId]);
        }
        $this->pdo->prepare('DELETE FROM place WHERE id = ?')->execute([self::PLACE]);
    }

    public function testTwoProcessesCreateEveryOrderOnce(): void
    {
        // Holds the first process in the middle of its second order
        $blocker = $this->connect();
        $blocker->beginTransaction();
        $blocker->prepare('SELECT id FROM recurring_order WHERE user_id = ? FOR UPDATE')->execute([$this->userIds[1]]);

        $first = $this->startCron();
        $this->waitUntilBlocked($first);

        self::assertSame(1, $this->orders($this->userIds[0]), 'The first order is committed before the second one is finished.');
        self::assertSame(0, $this->orders($this->userIds[1]));

        $second = $this->startCron();
        $second->wait();
        self::assertSame("Another run is in progress, nothing done.\n", $second->getOutput());
        self::assertSame(0, $second->getExitCode());
        self::assertTrue($first->isRunning());

        $blocker->rollBack();
        $first->wait();

        self::assertStringContainsString('Recurring orders: 2 created, 0 failed, 0 skipped.', $first->getOutput(), $first->getErrorOutput());
        self::assertSame(0, $first->getExitCode());
        self::assertSame([1, 1], array_map($this->orders(...), $this->userIds));

        // The lock is released
        $third = $this->startCron();
        $third->wait();
        self::assertSame("Recurring orders: 0 created, 0 failed, 0 skipped.\n", $third->getOutput());
    }

    private function startCron(): Process
    {
        $process = new Process([PHP_BINARY, 'bin/console', 'app:recurring-orders:process'], dirname(__DIR__, 3), ['APP_ENV' => 'test'], timeout: 60);
        $process->start();

        return $process;
    }

    private function waitUntilBlocked(Process $process): void
    {
        $until = microtime(true) + 30;

        while ($this->fetch('SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = \'Lock\'') !== '1') {
            self::assertTrue($process->isRunning(), 'The process ended: ' . $process->getOutput() . $process->getErrorOutput());
            self::assertLessThan($until, microtime(true), 'The process does not wait for the blocked order.');
            usleep(50_000);
        }
    }

    private function orders(int $userId): int
    {
        return (int) $this->fetch('SELECT COUNT(*) FROM "order" WHERE user_id = ?', [$userId]);
    }

    /**
     * @param list<scalar|null> $params
     */
    private function fetch(string $sql, array $params = []): string
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $value = $statement->fetchColumn();
        self::assertIsScalar($value);

        return (string) $value;
    }

    private function connect(): \PDO
    {
        self::assertIsString($_SERVER['DATABASE_URL']);
        $url = parse_url($_SERVER['DATABASE_URL']);
        self::assertIsArray($url);

        return new \PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $url['host'] ?? '', $url['port'] ?? 5432, ltrim($url['path'] ?? '', '/')),
            urldecode($url['user'] ?? ''),
            urldecode($url['pass'] ?? ''),
        );
    }
}
