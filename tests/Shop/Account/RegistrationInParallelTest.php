<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Account;

use CeskaKruta\Web\Exceptions\UserAlreadyRegistered;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Two real processes and committed data (see CouponUsageLimitInParallelTest).
 */
final class RegistrationInParallelTest extends TestCase
{
    private const EMAILS = ['soubezna@account.test', 'Soubezna@Account.TEST'];

    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = $this->connect();
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM "user" WHERE email = ?')->execute([self::EMAILS[0]]);
    }

    public function testOneEmailGetsOneAccount(): void
    {
        // Both are in the registration before any of them can look for the e-mail
        $blocker = $this->connect();
        $blocker->beginTransaction();
        $blocker->prepare('SELECT pg_advisory_xact_lock(?)')->execute([crc32('registration ' . self::EMAILS[0])]);

        $processes = [];
        foreach (self::EMAILS as $email) {
            $process = new Process([PHP_BINARY, __DIR__ . '/register.php', $email], env: ['APP_ENV' => 'test'], timeout: 60);
            $process->start();
            $processes[] = $process;
        }
        $this->waitUntilBlocked($processes);
        $blocker->rollBack();

        $results = array_map(static function (Process $process): string {
            $process->wait();

            return $process->getOutput() . $process->getErrorOutput();
        }, $processes);

        sort($results);
        self::assertSame([UserAlreadyRegistered::class, 'registered'], $results);

        $users = $this->pdo->prepare('SELECT COUNT(*) FROM "user" WHERE email = ?');
        $users->execute([self::EMAILS[0]]);
        self::assertSame(1, $users->fetchColumn());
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
            self::assertLessThan($until, microtime(true), 'The processes do not wait for each other.');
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
