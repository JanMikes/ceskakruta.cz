<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Sessions are rows of the database kept for 30 days, a visitor gets one with the first thing to remember.
 */
final class VisitWithoutSessionTest extends ShopWebTestCase
{
    #[DataProvider('pages')]
    public function testPageDoesNotCreateASession(string $url): void
    {
        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function pages(): \Generator
    {
        foreach ([
            '/', '/nase-nabidka', '/nase-nabidka/kruty-a-krocani', '/nase-nabidka/kruty-a-krocani/vahovy-kalendar', '/product/100', '/nakupni-kosik',
            '/objednavka/zpusob-doruceni', '/objednavka/kontaktni-udaje', '/dekujeme-za-objednavku', '/kontakt', '/prodejni-mista', '/aktuality', '/recepty',
            '/prihlaseni', '/registrace', '/zapomenute-heslo',
        ] as $url) {
            yield $url => [$url];
        }
    }

    public function testAnswersOfFormsAndTheCartNeedOne(): void
    {
        $this->addToCart(self::MEAT);

        self::assertCount(1, $this->client->getResponse()->headers->getCookies());
        self::assertCount(1, $this->cartLines());
    }

    public function testFormOfAVisitorWithoutASession(): void
    {
        $this->client->request('POST', '/odber-aktualit', ['subscribe_newsletter_form' => ['email' => 'bez-relace@newsletter.test', 'agreement' => '1', '_token' => 'csrf-token']]);

        $this->assertRedirectsTo('/');
        $this->client->followRedirect();
        $this->assertFlash('success', 'přihlásili jsme vás k oběru novinek');
    }
}
