<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Unit\Http;

use CeskaKruta\Web\Services\Http\LoggedApiRequest;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class LoggedApiRequestTest extends TestCase
{
    private const array OPTIONS = [
        'headers' => ['x-api-key' => 'secret-key', 'STW-Authorization' => 'secret-authorization'],
        'body' => '{"ClientOrderNumber":"18356","AddressTo":{"ContactName":"Jan Novák","PostalCode":"73532"},"DeliveryEmail":"jan@example.com","TotalWeight":22}',
    ];

    private TestHandler $records;

    protected function setUp(): void
    {
        $this->records = new TestHandler();
    }

    public function testLogsRequestAndResponse(): void
    {
        $content = $this->send(new MockResponse('{"ShipmentNumber":"S1","Email":"jan@example.com"}'));

        self::assertSame('{"ShipmentNumber":"S1","Email":"jan@example.com"}', $content, 'The caller gets the original.');

        [$request, $response] = $this->records->getRecords();
        self::assertSame('{"ClientOrderNumber":"18356","AddressTo":{"ContactName":"*** (9)","PostalCode":"73532"},"DeliveryEmail":"*** (15)","TotalWeight":22}', $request->context['body']);
        self::assertSame('{"ShipmentNumber":"S1","Email":"*** (15)"}', $response->context['body']);
        self::assertSame(200, $response->context['status']);
        self::assertSame($request->context['request_id'], $response->context['request_id']);
        $this->assertNothingPrivateLogged();
    }

    public function testLogsAnswerOfRefusedRequest(): void
    {
        try {
            $this->send(new MockResponse('{"Message":"Invalid PostalCode"}', ['http_code' => 422]), logContent: false);
            self::fail('The caller must learn about the refusal.');
        } catch (ClientExceptionInterface) {
        }

        self::assertSame('{"Message":"Invalid PostalCode"}', $this->records->getRecords()[1]->context['body']);
        self::assertSame(422, $this->records->getRecords()[1]->context['status']);
    }

    public function testLogsMissingAnswer(): void
    {
        try {
            $this->send(new MockResponse('', ['error' => 'Connection refused']));
            self::fail('The caller must learn about the error.');
        } catch (TransportExceptionInterface) {
        }

        self::assertCount(2, $this->records->getRecords());
        self::assertSame('Connection refused', $this->records->getRecords()[1]->context['error']);
    }

    public function testLongAnswerFitsInOneRecord(): void
    {
        $this->send(new MockResponse(str_repeat('<"ř">', 20_000)));

        self::assertLessThan(16_000, strlen(new JsonFormatter()->format($this->records->getRecords()[1])));
    }

    public function testContentCanBeLeftOut(): void
    {
        $this->send(new MockResponse('[1,2,3]'), logContent: false);

        self::assertNull($this->records->getRecords()[1]->context['body']);
        self::assertSame(7, $this->records->getRecords()[1]->context['size']);
    }

    private function send(MockResponse $response, bool $logContent = true): string
    {
        $client = new MockHttpClient($response, 'https://api.example.com');

        return new LoggedApiRequest(new Logger('partner_api', [$this->records]))
            ->send($client, 'boxxi', 'POST', '/v1/shipments', self::OPTIONS, $logContent);
    }

    private function assertNothingPrivateLogged(): void
    {
        foreach ($this->records->getRecords() as $record) {
            self::assertSame(Level::Info, $record->level, 'Warnings would go to Sentry.');
            self::assertDoesNotMatchRegularExpression('/secret|Novák|jan@/', new JsonFormatter()->format($record));
        }
    }
}
