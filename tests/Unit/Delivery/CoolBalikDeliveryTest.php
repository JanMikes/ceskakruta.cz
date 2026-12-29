<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Unit\Delivery;

use CeskaKruta\Web\Exceptions\CoolBalikUnavailable;
use CeskaKruta\Web\Services\CoolBalikDelivery;
use CeskaKruta\Web\Services\Http\LoggedApiRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CoolBalikDeliveryTest extends TestCase
{
    private const AREAS = '[{"Days": ["Tuesday", "Friday"], "CodesArray": [60200]}]';

    protected function setUp(): void
    {
        self::newRequest();
    }

    protected function tearDown(): void
    {
        self::newRequest();
    }

    /**
     * @param array<string, mixed> $info
     */
    #[DataProvider('failures')]
    public function testFailureIsNotTakenForNoDeliveryAndIsForgottenInAMinute(string $body, array $info): void
    {
        $clock = new MockClock();
        $client = new MockHttpClient([new MockResponse($body, $info), new MockResponse(self::AREAS)], 'https://boxxi.test');
        $delivery = new CoolBalikDelivery($client, new ArrayAdapter(clock: $clock), 'token', 'https://boxxi.test', new LoggedApiRequest(new NullLogger()), new NullLogger());

        foreach ([0, 30] as $seconds) {
            $clock->sleep($seconds);
            self::newRequest();

            try {
                $delivery->canDeliverToPostalCode('60200');
                self::fail('The outage is not reported.');
            } catch (CoolBalikUnavailable) {
                self::assertSame(1, $client->getRequestsCount());
            }
        }

        $clock->sleep(40);
        self::assertSame([2, 5], $delivery->getAllowedDaysForPostalCode('60200'));
        self::assertSame([2, 5], $delivery->getAllowedDaysForPostalCode('602 00'));
        self::assertTrue($delivery->canDeliverToPostalCode('602 00'));

        $clock->sleep(23 * 3600);
        self::newRequest();
        self::assertTrue($delivery->canDeliverToPostalCode('60200'));
        self::assertSame(2, $client->getRequestsCount(), 'The areas are kept for a day.');
    }

    /**
     * @return \Generator<string, array{string, array<string, mixed>}>
     */
    public static function failures(): \Generator
    {
        yield 'server error' => ['', ['http_code' => 503]];
        yield 'refused token' => ['{"message": "Unauthorized"}', ['http_code' => 401]];
        yield 'no connection' => ['', ['error' => 'Connection timed out']];
        yield 'empty answer' => ['', []];
        yield 'not JSON' => ['<html>Maintenance</html>', []];
        yield 'null' => ['null', []];
        yield 'error with status 200' => ['{"message": "Error"}', []];
        yield 'no areas' => ['[]', []];
        yield 'areas without codes' => ['[{"Days": ["Tuesday"], "CodesArray": null}]', []];
    }

    /**
     * The areas are kept in a static property for the rest of a request.
     */
    private static function newRequest(): void
    {
        (new \ReflectionProperty(CoolBalikDelivery::class, 'mapping'))->setValue(null, null);
    }
}
