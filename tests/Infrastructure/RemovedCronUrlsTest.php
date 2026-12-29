<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The crons are console commands, nobody can start them from the internet.
 */
final class RemovedCronUrlsTest extends WebTestCase
{
    #[DataProvider('urls')]
    public function testCronUrlDoesNotExist(string $url): void
    {
        self::createClient()->request('GET', $url);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function urls(): iterable
    {
        yield ['/cron'];
        yield ['/cron/recurring-order-trigger'];
        yield ['/cron/send-email'];
        yield ['/cron/send-email?token=test-cron-token'];
    }
}
