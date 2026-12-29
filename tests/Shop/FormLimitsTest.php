<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop;

use CeskaKruta\Web\Tests\Support\HttpMock;
use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Numbers in config/packages/rate_limiter_shop.php.
 */
final class FormLimitsTest extends ShopWebTestCase
{
    private const REFUSED = 'Formulář byl odeslán příliš mnohokrát. Zkuste to prosím znovu za ';

    #[DataProvider('orderLimits')]
    public function testOrder(string $limiter, string $key, int $limit): void
    {
        $this->prepareOrder();
        $orders = $this->ordersCount();
        $this->consume($limiter, $key, $limit);

        $this->finishOrder();
        $this->assertRedirectsTo('/objednavka/rekapitulace');
        $crawler = $this->client->followRedirect();
        $this->assertFlash('warning', self::REFUSED);
        self::assertStringContainsString('Zvonit dvakrát', self::text($crawler));
        self::assertSame($orders, $this->ordersCount());
        self::assertCount(1, $this->cartLines());
    }

    /**
     * @return \Generator<string, array{string, string, int}>
     */
    public static function orderLimits(): \Generator
    {
        yield 'from one address' => ['order_address', '127.0.0.1', 40];
        yield 'for one e-mail in any letter case' => ['order_email', 'jana@example.test', 15];
    }

    public function testLastAllowedOrderAndAnotherAddress(): void
    {
        $this->consume('order_address', '127.0.0.1', 39);
        $this->consume('order_email', 'jana@example.test', 13);

        foreach (['127.0.0.1', '203.0.113.7'] as $address) {
            $this->client->setServerParameter('REMOTE_ADDR', $address);
            $this->prepareOrder();
            $this->finishOrder();
            $this->assertRedirectsTo('/dekujeme-za-objednavku');
        }
    }

    public function testStaffIsNotLimited(): void
    {
        $this->consume('order_address', '127.0.0.1', 40);
        $this->consume('order_email', 'jana@example.test', 15);
        $this->connection()->update('"user"', ['is_admin' => 1], ['id' => self::CUSTOMER_ID]);
        $this->login();

        $this->prepareOrder();
        $this->finishOrder();

        $this->assertRedirectsTo('/dekujeme-za-objednavku');
    }

    public function testNewsletter(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $crawler = $this->subscribe($i % 2 === 1 ? 'odberatel@limit.test' : 'Odberatel@LIMIT.test');
            self::assertSame($i === 6, str_contains($this->flashes('warning'), self::REFUSED), (string) $i);
        }
        // The page of the form has the address filled in, the next one does not
        self::assertSame('Odberatel@LIMIT.test', self::newsletterEmail($crawler));
        self::assertSame('', self::newsletterEmail($this->client->request('GET', '/kontakt')));

        $this->subscribe('jiny@limit.test');
        $this->assertFlash('success', 'přihlásili jsme vás k oběru novinek');

        // The whole network of one customer counts as one address
        $this->consume('newsletter_address', '2001:db8:1:2::', 20);
        $this->client->setServerParameter('REMOTE_ADDR', '2001:db8:1:2:aaaa::1');
        $this->subscribe('dalsi@limit.test');
        $this->assertFlash('warning', self::REFUSED);
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM newsletter WHERE email = \'dalsi@limit.test\''));
    }

    public function testRegistration(): void
    {
        $users = $this->fetchInt('SELECT COUNT(*) FROM "user"');

        foreach (['registration_address' => ['127.0.0.1', 15], 'registration_email' => ['nova@limit.test', 5]] as $limiter => [$key, $limit]) {
            $this->consume($limiter, $key, $limit);
            $crawler = $this->client->request('GET', '/registrace');
            $crawler = $this->client->submit($crawler->filter('form[name="registration_form"]')->form(), [
                'registration_form[name]' => 'Nová Zákaznice',
                'registration_form[email]' => 'nova@limit.test',
                'registration_form[password]' => 'heslo-123',
            ]);

            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString(self::REFUSED, self::text($crawler->filter('form[name="registration_form"]')));
            self::assertSame('Nová Zákaznice', $crawler->filter('input[name="registration_form[name]"]')->attr('value'));
            self::assertCount(0, $this->sentEmails());
            $this->client->setServerParameter('REMOTE_ADDR', '203.0.113.7');
        }

        self::assertSame($users, $this->fetchInt('SELECT COUNT(*) FROM "user"'));
    }

    public function testAres(): void
    {
        $this->login();
        $this->consume('ares_email', self::CUSTOMER_EMAIL, 20);

        $crawler = $this->client->request('GET', '/uzivatel/upravit-muj-ucet');
        $form = $crawler->selectButton('Načíst z ARESu')->form(['user_info_form[companyId]' => '26866935']);
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::REFUSED, self::text($crawler->filter('form[name="user_info_form"]')));
        self::assertSame('26866935', $crawler->filter('input[name="user_info_form[companyId]"]')->attr('value'));
        self::assertSame([], HttpMock::requests());

        // Saving has no limit
        $this->client->submit($crawler->selectButton('Uložit')->form());
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('lengths')]
    public function testLengthsOfTheOrder(array $values, bool $isValid): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));

        $crawler = $this->submitContactInfo($values);

        if ($isValid) {
            $this->assertLiveRedirect('/objednavka/rekapitulace');
        } else {
            self::assertFalse($this->client->getResponse()->headers->has('Location'));
            self::assertCount(count($values), $crawler->filter('.invalid-feedback'));
        }
    }

    /**
     * @return \Generator<string, array{array<string, string>, bool}>
     */
    public static function lengths(): \Generator
    {
        $values = static fn (int $more): array => [
            'name' => str_repeat('ž', 64 + $more),
            'email' => str_repeat('a', 60) . '@' . str_repeat('b', 32 + $more) . '.test',
            'phone' => str_repeat('7', 40 + $more),
            'note' => str_repeat('ž', 1000 + $more),
        ];

        yield 'longest' => [$values(0), true];
        yield 'too long' => [$values(1), false];
    }

    public function testLengthOfTheNoteOfAnItem(): void
    {
        $this->addToCart(self::MEAT, '1');

        foreach ([255 => 'Košík přepočítán', 256 => 'Poznámka k položce může mít nejvýše 255 znaků'] as $length => $message) {
            $crawler = $this->client->request('GET', '/nakupni-kosik');
            $this->client->submit($crawler->selectButton('Přepočítat')->form(), ['change_cart_item_form[note]' => str_repeat('ž', $length)]);
            $this->client->followRedirect();
            self::assertStringContainsString($message, $this->flashes('success') . $this->flashes('danger'));
        }
        self::assertSame(str_repeat('ž', 255), $this->cartLines()[0]['note']);
    }

    private function prepareOrder(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo(['email' => 'Jana@Example.test']);
        $this->assertLiveRedirect('/objednavka/rekapitulace');
    }

    private function subscribe(string $email): Crawler
    {
        $crawler = $this->client->request('GET', '/kontakt');
        $this->client->submit($crawler->filter('form[action="/odber-aktualit"]')->form(), [
            'subscribe_newsletter_form[email]' => $email,
            'subscribe_newsletter_form[agreement]' => true,
        ]);
        $this->assertRedirectsTo('/kontakt');

        return $this->client->followRedirect();
    }

    private static function newsletterEmail(Crawler $crawler): string
    {
        return (string) $crawler->filter('input[name="subscribe_newsletter_form[email]"]')->attr('value');
    }

    private function consume(string $limiter, string $key, int $tokens): void
    {
        $factory = self::getContainer()->get('limiter.' . $limiter);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        self::assertTrue($factory->create($key)->consume($tokens)->isAccepted());
    }
}
