<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Checkout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Double click: two real processes with one session in the database (see CouponUsageLimitInParallelTest).
 */
final class FinishOrderTwiceTest extends TestCase
{
    private const EMAIL = 'dvojklik@finish.test';

    private \PDO $pdo;
    private string $sessionId;

    protected function setUp(): void
    {
        $this->pdo = $this->connect();
        $this->sessionId = $this->process()->mustRun()->getOutput();
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM "order" WHERE email = ?')->execute([self::EMAIL]);
        $this->pdo->prepare('DELETE FROM sessions WHERE sess_id = ?')->execute([$this->sessionId]);
    }

    public function testCreatesOneOrder(): void
    {
        // Both clicks are on the server before any of them can read the cart
        $blocker = $this->connect();
        $blocker->beginTransaction();
        $blocker->prepare('SELECT sess_id FROM sessions WHERE sess_id = ? FOR UPDATE')->execute([$this->sessionId]);

        $processes = [$this->process($this->sessionId), $this->process($this->sessionId)];
        foreach ($processes as $process) {
            $process->start();
        }
        $this->waitUntilBlocked($processes);
        $blocker->rollBack();

        foreach ($processes as $process) {
            $process->wait();
            self::assertSame('302 /dekujeme-za-objednavku', $process->getOutput() . $process->getErrorOutput());
        }

        $orders = $this->pdo->prepare('SELECT COUNT(*) FROM "order" WHERE email = ?');
        $orders->execute([self::EMAIL]);
        self::assertSame(1, $orders->fetchColumn());
    }

    private function process(string ...$arguments): Process
    {
        return new Process([PHP_BINARY, __DIR__ . '/finish-order.php', ...$arguments], env: ['APP_ENV' => 'test'], timeout: 60);
    }

    /**
     * @param list<Process> $processes
     */
    private function waitUntilBlocked(array $processes): void
    {
        $until = microtime(true) + 30;
        $blocked = $this->pdo->prepare('SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = \'Lock\'');

        while ($blocked->execute() && $blocked->fetchColumn() !== count($processes)) {
            foreach ($processes as $process) {
                self::assertTrue($process->isRunning(), 'The process ended: ' . $process->getOutput() . $process->getErrorOutput());
            }
            self::assertLessThan($until, microtime(true), 'The processes do not wait for the session.');
            usleep(50_000);
        }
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
