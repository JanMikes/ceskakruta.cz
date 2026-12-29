<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Checkout;

use CeskaKruta\Web\Tests\Support\OverridesEnv;
use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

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
        self::assertStringContainsString("fbq('track', 'Purchase'", $page->html());
        self::assertStringContainsString("gtag('event', 'purchase'", $page->html());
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
