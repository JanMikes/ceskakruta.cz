<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Checkout;

use CeskaKruta\Web\Exceptions\CouponUsageLimitReached;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Two real processes and committed data, the other tests share one connection (see ProcessDueRecurringOrdersInParallelTest).
 */
final class CouponUsageLimitInParallelTest extends TestCase
{
    private const CODE = 'POSLEDNIKUS';
    private const EMAILS = ['paralelni1@coupon.test', 'paralelni2@coupon.test'];

    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = $this->connect();
        $this->pdo->prepare('INSERT INTO coupon (code, percent_value, usage_limit, ins_dt) VALUES (?, 10, 1, NOW())')->execute([self::CODE]);
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM "order" WHERE email IN (?, ?)')->execute(self::EMAILS);
        $this->pdo->prepare('DELETE FROM coupon WHERE code = ?')->execute([self::CODE]);
    }

    public function testLastUseIsNotGivenToTwoOrders(): void
    {
        // Both processes get to the coupon before any of them can count its orders
        $blocker = $this->connect();
        $blocker->beginTransaction();
        $blocker->prepare('SELECT id FROM coupon WHERE code = ? FOR UPDATE')->execute([self::CODE]);

        $processes = [];
        foreach (self::EMAILS as $email) {
            $process = new Process([PHP_BINARY, __DIR__ . '/order-with-coupon.php', $email, self::CODE], env: ['APP_ENV' => 'test'], timeout: 60);
            $process->start();
            $processes[] = $process;
        }
        $this->waitUntilBlocked($processes);
        self::assertSame(0, $this->orders());

        $blocker->rollBack();
        $results = array_map(static function (Process $process): string {
            $process->wait();

            return $process->getOutput() . $process->getErrorOutput();
        }, $processes);

        sort($results);
        self::assertSame([CouponUsageLimitReached::class, 'created'], $results);
        self::assertSame(1, $this->orders());
    }

    /**
     * @param list<Process> $processes
     */
    private function waitUntilBlocked(array $processes): void
    {
        $until = microtime(true) + 30;

        while ($this->fetchInt('SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = \'Lock\'') !== count($processes)) {
            foreach ($processes as $process) {
                self::assertTrue($process->isRunning(), 'The process ended: ' . $process->getOutput() . $process->getErrorOutput());
            }
            self::assertLessThan($until, microtime(true), 'The processes do not wait for the coupon.');
            usleep(50_000);
        }
    }

    private function orders(): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM "order" WHERE coupon_id = (SELECT id FROM coupon WHERE code = \'' . self::CODE . '\')');
    }

    private function fetchInt(string $sql): int
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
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
