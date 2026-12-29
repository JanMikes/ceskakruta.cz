<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\Tests\Support\IntegrationTestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Tests use mocked sessions, this one checks the real handler with the `sessions` table of the migration.
 */
final class SessionStorageTest extends IntegrationTestCase
{
    /**
     * The handler has its own connection, so nothing is rolled back after the test.
     */
    public function testSessionIsStoredInTheDatabase(): void
    {
        $id = 'phpunit' . bin2hex(random_bytes(10));
        // Not only text: serialized private properties contain NUL bytes
        $data = "_sf2_attributes|a:1:{s:4:\"cart\";s:3:\"\0ž\";}";

        $writer = $this->handler();
        $writer->open('', 'PHPSESSID');
        self::assertSame('', $writer->read($id));
        self::assertTrue($writer->write($id, $data));
        $writer->close();

        $reader = $this->handler();
        $reader->open('', 'PHPSESSID');
        self::assertSame($data, $reader->read($id));
        self::assertTrue($reader->destroy($id));
        $reader->close();
    }

    private function handler(): PdoSessionHandler
    {
        // A new kernel = another request, maybe in another container
        self::ensureKernelShutdown();

        return self::getContainer()->get(PdoSessionHandler::class);
    }
}
