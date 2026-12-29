<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Checkout;

use CeskaKruta\Web\Tests\Support\OverridesEnv;
use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Process\Process;

/**
 * Google, Facebook and Seznam: only with TRACKING_ENABLED, off by default.
 */
final class TrackingTest extends ShopWebTestCase
{
    use OverridesEnv;

    protected function tearDown(): void
    {
        $this->restoreEnv();

        parent::tearDown();
    }

    public function testNothingIsReportedByDefault(): void
    {
        $page = $this->thankYouPage();

        self::assertStringContainsString('Vaše objednávka dostala číslo', $page->filter('section.content-section')->text());
        self::assertDoesNotMatchRegularExpression('/gtag|fbq|G-P82V1HXZ5H|1628425517696131|data-controller="conversion"/', $page->html());
    }

    public function testScriptsAndPurchaseAreInThePageWhenEnabled(): void
    {
        $page = $this->thankYouPage('1');

        $body = $page->filter('body');
        self::assertSame('G-P82V1HXZ5H', $body->attr('data-cookie-panel-google-tag-id-value'));
        self::assertSame('1628425517696131', $body->attr('data-cookie-panel-facebook-pixel-id-value'));
        self::assertSame('289', $page->filter('[data-controller="conversion"]')->attr('data-conversion-order-total-value'));
    }

    /**
     * Runs the script of the page: `gtag` and `fbq` are defined by the cookie panel only after the consent.
     */
    #[DataProvider('visitors')]
    public function testPurchaseIsSentOnlyWithConsent(string $consent, bool $scriptsLoaded, bool $sent): void
    {
        $page = $this->thankYouPage('1');
        $orderId = $this->lastInsertedId('order');

        $script = sprintf(
            'const calls = []; const window = globalThis; globalThis.localStorage = { getItem: () => %s }; %s %s; console.log(JSON.stringify(calls));',
            $consent,
            $scriptsLoaded ? 'window.gtag = window.fbq = (...args) => calls.push(args);' : '',
            implode("\n", $page->filter('main script')->each(static fn (Crawler $node): string => $node->text(normalizeWhitespace: false))),
        );
        $process = new Process(['node', '--input-type=commonjs', '-'], input: $script);
        $process->mustRun();

        self::assertSame($sent ? [
            ['track', 'Purchase', ['value' => 289, 'currency' => 'CZK']],
            ['event', 'purchase', ['transaction_id' => $orderId, 'value' => 289, 'currency' => 'CZK']],
        ] : [], json_decode($process->getOutput(), true));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function visitors(): iterable
    {
        yield 'accepted' => ["'accepted'", true, true];
        yield 'accepted, scripts blocked' => ["'accepted'", false, false];
        yield 'not answered' => ['null', false, false];
        yield 'rejected' => ["'rejected'", false, false];
        yield 'withdrawn after the scripts were loaded' => ["'rejected'", true, false];
    }

    private function thankYouPage(null|string $enabled = null): Crawler
    {
        if ($enabled !== null) {
            $this->setEnv('TRACKING_ENABLED', $enabled);
            self::ensureKernelShutdown();
            $this->client = self::createClient();
        }

        $this->addToCart(self::MEAT);
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo();
        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/dekujeme-za-objednavku');

        return $this->client->followRedirect();
    }
}
