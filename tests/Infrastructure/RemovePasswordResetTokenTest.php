<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\Services\Sentry\RemovePasswordResetToken;
use CeskaKruta\Web\Tests\Support\IntegrationTestCase;
use Sentry\Breadcrumb;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\TransactionContext;
use function Sentry\startTransaction;

final class RemovePasswordResetTokenTest extends IntegrationTestCase
{
    private const string TOKEN = '0123456789abcdef0123456789abcd';
    private const string URL = 'https://web.test/obnoveni-hesla/' . self::TOKEN;

    public function testTokenIsRemovedEverywhere(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => self::URL . '?a=1', 'method' => 'GET', 'headers' => ['Referer' => [self::URL]]]);
        $event->setTransaction('GET ' . self::URL);
        $event->setTags(['url' => self::URL]);
        $event->setExtra(['request_uri' => self::URL, 'count' => 5]);
        $event->setContext('trace', ['data' => ['http.url' => self::URL]]);
        $event->setMessage('Error at %s', [self::URL], 'Error at ' . self::URL);
        $event->setBreadcrumb([new Breadcrumb('info', 'default', 'request', 'Matched ' . self::URL, ['uri' => self::URL])]);
        $frame = new Frame('write', 'Stream.php', 1);
        $frame->setVars(['bytes' => '<a href="' . self::URL . '">odkaz</a>', 'nested' => [self::URL]]);
        $exception = new ExceptionDataBag(new \RuntimeException('Failed: ' . self::URL));
        $exception->setStacktrace(new Stacktrace([$frame]));
        $event->setExceptions([$exception]);
        $span = startTransaction(new TransactionContext())->startChild(new SpanContext());
        $span->setDescription('GET ' . self::URL);
        $span->setTags(['url' => self::URL]);
        $span->setData(['url' => self::URL, 'size' => 10]);
        $event->setSpans([$span]);

        $event = (new RemovePasswordResetToken())($event);

        self::assertStringNotContainsString(self::TOKEN, print_r($event, true));
        self::assertSame(['url' => 'https://web.test/obnoveni-hesla/[token]?a=1', 'method' => 'GET', 'headers' => ['Referer' => ['https://web.test/obnoveni-hesla/[token]']]], $event->getRequest());
        self::assertSame(['bytes' => '<a href="https://web.test/obnoveni-hesla/[token]">odkaz</a>', 'nested' => ['https://web.test/obnoveni-hesla/[token]']], $frame->getVars());
        self::assertSame(['request_uri' => 'https://web.test/obnoveni-hesla/[token]', 'count' => 5], $event->getExtra());
        self::assertSame('Matched https://web.test/obnoveni-hesla/[token]', $event->getBreadcrumbs()[0]->getMessage());
    }

    public function testOtherAddressesStay(): void
    {
        $event = Event::createEvent();
        $request = ['url' => 'https://web.test/uzivatel/objednavky/15', 'headers' => ['Referer' => ['https://web.test/obnoveni-hesla']]];
        $event->setRequest($request);

        self::assertSame($request, (new RemovePasswordResetToken())($event)->getRequest());
    }

    public function testSentryUsesItForErrorsAndTransactions(): void
    {
        $options = self::getContainer()->get(ClientInterface::class)->getOptions();

        self::assertInstanceOf(RemovePasswordResetToken::class, $options->getBeforeSendCallback());
        self::assertInstanceOf(RemovePasswordResetToken::class, $options->getBeforeSendTransactionCallback());
    }
}
