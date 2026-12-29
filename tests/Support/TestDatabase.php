<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Support;

use CeskaKruta\Web\CeskaKrutaKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Recreates the test database the way a new production one is made: CREATE DATABASE, then all migrations.
 * After that tests/database/fixtures.sql and the fixtures of the sections are loaded.
 */
final class TestDatabase
{
    private const FIXTURES_FILE = __DIR__ . '/../database/fixtures.sql';
    private const FIXTURES_DIR = __DIR__ . '/../database/fixtures';

    public static function recreate(string $databaseUrl): void
    {
        $url = parse_url($databaseUrl);

        if ($url === false || !isset($url['host'], $url['path'])) {
            throw new \RuntimeException('Can not parse DATABASE_URL for tests.');
        }

        $databaseName = ltrim($url['path'], '/');

        // Safety net: this drops the database, so never touch anything that is not explicitly a test database
        if (!str_ends_with($databaseName, '_test') || preg_match('/^[a-z0-9_]+$/', $databaseName) !== 1) {
            throw new \RuntimeException(sprintf('Refusing to recreate database "%s", test database name must end with "_test".', $databaseName));
        }

        $connect = static fn (string $database): \PDO => new \PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $url['host'], $url['port'] ?? 5432, $database),
            urldecode($url['user'] ?? ''),
            urldecode($url['pass'] ?? ''),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );

        $server = $connect('postgres');
        $server->exec(sprintf('DROP DATABASE IF EXISTS "%s"', $databaseName));
        // Same properties as production (Czech sorting, Prague time), whatever the server's defaults are
        $server->exec(sprintf('CREATE DATABASE "%s" TEMPLATE template0 ENCODING \'UTF8\' LOCALE_PROVIDER icu ICU_LOCALE \'cs-CZ\' LOCALE \'C.UTF-8\'', $databaseName));
        $server->exec(sprintf('ALTER DATABASE "%s" SET timezone = \'Europe/Prague\'', $databaseName));

        self::migrate();

        $pdo = $connect($databaseName);

        // Per-section fixtures (each section has its own id range, see PLAN §4.6)
        foreach ([self::FIXTURES_FILE, ...(glob(self::FIXTURES_DIR . '/*.sql') ?: [])] as $file) {
            self::executeFile($pdo, $file);
        }

        self::resetSequences($pdo);
    }

    private static function migrate(): void
    {
        $kernel = new CeskaKrutaKernel('test', (bool) $_SERVER['APP_DEBUG']);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();

        $input = new ArrayInput(['command' => 'doctrine:migrations:migrate', '--allow-no-migration' => true]);
        $input->setInteractive(false);

        if ($application->run($input, $output) !== 0) {
            throw new \RuntimeException("Migrations of the test database failed:\n" . $output->fetch());
        }

        $kernel->shutdown();
        // The error handler registered by the kernel does not belong to the tests
        restore_exception_handler();
    }

    private static function executeFile(\PDO $pdo, string $file): void
    {
        $sql = file_get_contents($file);

        if ($sql === false) {
            throw new \RuntimeException(sprintf('Can not read "%s".', $file));
        }

        try {
            // The whole file is one query, i.e. one transaction, an error in any statement is reported
            $pdo->exec($sql);
        } catch (\PDOException $exception) {
            throw new \RuntimeException(sprintf("Failed SQL in %s:\n%s", basename($file), $exception->getMessage()), previous: $exception);
        }
    }

    /**
     * Fixtures have their own ids, the next generated id continues after the highest one (as in the imported production data).
     */
    private static function resetSequences(\PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            DO $$
            DECLARE
                t text;
            BEGIN
                FOR t IN SELECT table_name FROM information_schema.columns WHERE table_schema = 'public' AND is_identity = 'YES' LOOP
                    EXECUTE format('SELECT setval(pg_get_serial_sequence(%L, ''id''), COALESCE(MAX(id), 0) + 1, false) FROM %I', format('%I', t), t);
                END LOOP;
            END
            $$
            SQL);
    }
}
