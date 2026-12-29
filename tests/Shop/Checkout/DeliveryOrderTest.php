<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Checkout;

use CeskaKruta\Web\Tests\Support\HttpMock;
use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Home delivery: own delivery (place 20, postal codes hardcoded in CeskaKrutaDelivery) or CoolBalík (place 21, postal
 * codes from the Boxxi API), minimal price and fees.
 */
final class DeliveryOrderTest extends ShopWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->insertOwnDeliveryPlace();
    }

    public function testOwnDeliveryOrder(): void
    {
        $day = self::shopDay(3);
        $this->addToCart(self::MEAT, '4', ['pack' => '1']);
        $this->submitDeliveryAddress('700 30');
        $this->assertLiveRedirect('/objednavka/datum-objednavky');
        $this->chooseDate($day);
        $this->submitContactInfo(['payByCard' => '1']);
        $this->assertLiveRedirect('/objednavka/rekapitulace');

        $recapitulation = self::text($this->client->request('GET', '/objednavka/rekapitulace')->filter('section.content-section')->first());
        foreach (['Rozvoz Náš rozvoz Dlouhá 5, Ostrava', 'Doprava: 195 Kč Balné: 35 Kč', '1 401 Kč', 'Platba kartou při předávce'] as $expected) {
            self::assertStringContainsString($expected, $recapitulation);
        }

        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/dekujeme-za-objednavku');

        $order = $this->lastOrder();
        self::assertSame([
            'place_id' => self::PLACE_OWN_DELIVERY,
            'date' => $day->format('Y-m-d'),
            'pay_by_card' => 1,
            'delivery_street' => 'Dlouhá 5',
            'delivery_city' => 'Ostrava',
            'delivery_postal_code' => '70030', // saved without the space
            'price_total' => 1401.0, // 1156 + 15 packing + 35 + 195
        ], self::only($order, 'place_id', 'date', 'pay_by_card', 'delivery_street', 'delivery_city', 'delivery_postal_code', 'price_total'));
        self::assertSame(['is_packed' => 1, 'price_total' => 1156], self::only($this->orderItems(self::intValue($order['id']))[0], 'is_packed', 'price_total'));

        [$shopMail, $customerMail] = array_map(self::mailText(...), $this->sentEmails());
        self::assertStringContainsString('Dlouhá 5, Ostrava 70030', $shopMail);
        self::assertStringContainsString('Rozvoz (Náš rozvoz) na adresu: Dlouhá 5, Ostrava 70030 Platba kartou při předávce', $customerMail);
        self::assertStringContainsString('Doprava: 195 Kč Balné: 35 Kč', $customerMail);
        self::assertStringContainsString('Orientační cena celkem: 1 401 Kč', $customerMail);

        self::assertSame([], HttpMock::requests(), 'Own delivery postal codes never ask Boxxi.');
    }

    public function testCashPayment(): void
    {
        $this->addToCart(self::MEAT, '4');
        $this->submitDeliveryAddress(self::ZIP_OWN_DELIVERY);
        $this->chooseDate(self::shopDay(3));
        $this->submitContactInfo(['payByCard' => '0']);

        $this->client->request('GET', '/objednat');

        self::assertSame(0, $this->lastOrder()['pay_by_card']);
        self::assertStringContainsString('Platba hotově při předávce', self::mailText($this->sentEmails()[1]));
    }

    public function testOwnDeliveryIsFreeOnlyAboveFiveThousand(): void
    {
        $this->connection()->update('product', ['price' => 5000], ['id' => self::HAM]);
        $this->addToCart(self::HAM, '1');
        $this->submitDeliveryAddress(self::ZIP_OWN_DELIVERY);
        self::assertSame(5000 + 35 + 195, $this->cartTotal());

        $this->connection()->update('product', ['price' => 5001], ['id' => self::HAM]);
        self::assertSame(5001 + 35, $this->cartTotal());
    }

    /**
     * The limit includes packing and delivery: 1000 Kč with the 230 Kč of fees = goods for 770 Kč.
     */
    public function testMinimalPriceOfDelivery(): void
    {
        $this->connection()->update('product', ['price' => 769], ['id' => self::HAM]);
        $this->addToCart(self::HAM, '1');
        $this->submitDeliveryAddress(self::ZIP_OWN_DELIVERY);
        $this->chooseDate(self::shopDay(3));
        $this->submitContactInfo(['payByCard' => '0']);
        $this->assertLiveRedirect('/objednavka/kontaktni-udaje');

        $crawler = $this->client->request('GET', '/nakupni-kosik');
        self::assertStringContainsString('Minimální hodnota objednávky pro rozvoz je 1 000 Kč.', self::text($crawler->filter('section.content-section')));
        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/nakupni-kosik');

        $this->connection()->update('product', ['price' => 770], ['id' => self::HAM]);
        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/dekujeme-za-objednavku');
        self::assertSame(1000.0, $this->lastOrder()['price_total']);
    }

    public function testOwnDeliveryOffersOnlyTheDaysOfThePostalCode(): void
    {
        // 779 00 Olomouc: Monday only
        $this->submitDeliveryAddress('77900');
        $this->assertLiveRedirect('/objednavka/datum-objednavky');

        $this->client->request('GET', '/objednavka/vybrat-datum/' . self::shopDay(2)->format('Y-m-d'));
        $this->assertRedirectsTo('/objednavka/datum-objednavky');
        $this->chooseDate(self::shopDay(1));
    }

    public function testCoolBalikOrder(): void
    {
        $friday = self::shopDay(5);
        $this->queueCoolBalikAreas();
        $this->addToCart(self::MEAT, '4');
        $this->addToCart(self::HAM, '1');
        $this->submitDeliveryAddress('602 00', 'Květná 7', 'Brno');
        $this->assertLiveRedirect('/objednavka/datum-objednavky');
        $this->chooseDate($friday);

        // CoolBalík has no choice of payment: the form sends an empty value = cash
        $crawler = $this->client->request('GET', '/objednavka/kontaktni-udaje');
        self::assertCount(0, $crawler->filter('input[type="radio"][name="order_form[payByCard]"]'));
        $this->submitContactInfo();
        $this->assertLiveRedirect('/objednavka/rekapitulace');

        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/dekujeme-za-objednavku');

        $order = $this->lastOrder();
        self::assertSame([
            'place_id' => self::PLACE_COOL_BALIK,
            'date' => $friday->format('Y-m-d'),
            'pay_by_card' => 0,
            'delivery_street' => 'Květná 7',
            'delivery_city' => 'Brno',
            'delivery_postal_code' => '60200',
            'price_total' => 1490.0, // 1156 + 15 packing + 89 + 35 + 195
        ], self::only($order, 'place_id', 'date', 'pay_by_card', 'delivery_street', 'delivery_city', 'delivery_postal_code', 'price_total'));
        // The place forces packing of everything, even of the product which can not be packed (price 0)
        self::assertSame([
            ['is_packed' => 1, 'price_packing' => 15, 'price_total' => 1156],
            ['is_packed' => 1, 'price_packing' => 0, 'price_total' => 89],
        ], array_map(static fn (array $item): array => self::only($item, 'is_packed', 'price_packing', 'price_total'), $this->orderItems(self::intValue($order['id']))));

        $customerMail = self::mailText($this->sentEmails()[1]);
        self::assertStringContainsString('Rozvoz (CoolBalík) na adresu: Květná 7, Brno 60200 Platba hotově při předávce', $customerMail);

        $requests = HttpMock::requests();
        self::assertCount(1, $requests, 'The areas are loaded once and cached.');
        self::assertSame(['GET', 'https://api.boxxi-logistics.cz/areas'], [$requests[0]['method'], $requests[0]['url']]);
        self::assertContains('x-api-key: test-token', $requests[0]['headers']);
    }

    public function testCoolBalikIsNeverFree(): void
    {
        $this->queueCoolBalikAreas();
        $this->connection()->update('product', ['price' => 6000], ['id' => self::HAM]);
        $this->addToCart(self::HAM, '1');
        $this->submitDeliveryAddress(self::ZIP_COOL_BALIK);

        self::assertSame(6230, $this->cartTotal());
    }

    public function testCoolBalikDaysAreTheIntersectionOfTheAreaAndThePlace(): void
    {
        // The place serves Tuesday and Friday, the area Tuesday and Wednesday
        $this->queueCoolBalikAreas([60200 => ['Tuesday', 'Wednesday']]);
        $this->submitDeliveryAddress(self::ZIP_COOL_BALIK);

        foreach ([3, 5] as $refusedDay) {
            $this->client->request('GET', '/objednavka/vybrat-datum/' . self::shopDay($refusedDay)->format('Y-m-d'));
            $this->assertRedirectsTo('/objednavka/datum-objednavky');
        }
        $this->chooseDate(self::shopDay(2));
    }

    public function testUnsupportedPostalCode(): void
    {
        $this->queueCoolBalikAreas();

        $crawler = $this->submitDeliveryAddress('11000', city: 'Praha');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('na tuto adresu aktuálně nerozvážíme', self::text($crawler));
        $this->client->request('GET', '/objednavka/datum-objednavky');
        $this->assertRedirectsTo('/objednavka/zpusob-doruceni');
    }

    /**
     * Postal codes known to CeskaKrutaDelivery without any delivery day are left to CoolBalík.
     */
    public function testPostalCodeWithoutOwnDeliveryDaysFallsBackToCoolBalik(): void
    {
        $this->queueCoolBalikAreas([68601 => ['Tuesday']]);

        $this->submitDeliveryAddress('68601');
        $this->assertLiveRedirect('/objednavka/datum-objednavky');

        $crawler = $this->client->request('GET', '/objednavka/zpusob-doruceni');
        self::assertStringContainsString('(Zvoleno)', self::text($crawler->filter('a[href="#delivery"]')));
        $this->chooseDate(self::shopDay(2)); // Tuesday is not a day of the 686 01 own delivery
    }

    /**
     * SUSPECTED BUG: a refused address is saved anyway and the previously chosen delivery place stays, so the cart is left
     * with a place that does not deliver to the address (no date can be chosen then).
     */
    public function testUnsupportedPostalCodeKeepsThePreviousDeliveryPlace(): void
    {
        $this->queueCoolBalikAreas();
        $this->submitDeliveryAddress(self::ZIP_OWN_DELIVERY);
        $this->submitDeliveryAddress('11000', 'Jiná 9', 'Praha');

        $crawler = $this->client->request('GET', '/objednavka/zpusob-doruceni');
        self::assertStringContainsString('(Zvoleno)', self::text($crawler->filter('a[href="#delivery"]')));
        self::assertSame('Jiná 9', $crawler->filter('input[name="delivery_form[street]"]')->attr('value'));
        $this->client->request('GET', '/objednavka/vybrat-datum/' . self::shopDay(3)->format('Y-m-d'));
        $this->assertRedirectsTo('/objednavka/datum-objednavky');
    }

    public function testAddressValidation(): void
    {
        $crawler = $this->submitDeliveryAddress('7003', 'Dlouhá');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Ulice musí obsahovat číslo popisné.', self::text($crawler));
        self::assertStringContainsString('musí být ve formátu "123 45" nebo "12345"', self::text($crawler));
    }

    public function testBoxxiOutageIsExplainedAndKeepsTheCart(): void
    {
        $this->submitDeliveryAddress(self::ZIP_OWN_DELIVERY);
        HttpMock::queue(new MockResponse('', ['http_code' => 503]));

        foreach (['Jiná 9', 'Jiná 10'] as $street) {
            $crawler = $this->submitDeliveryAddress(self::ZIP_COOL_BALIK, $street, 'Brno');

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Zkuste to prosím za pár minut znovu.', self::text($crawler->filter('.alert-danger')));
        }
        self::assertCount(1, HttpMock::requests(), 'Boxxi is not asked by every page during the outage.');

        // The unchecked address did not get to the previously chosen place
        $crawler = $this->client->request('GET', '/objednavka/zpusob-doruceni');
        self::assertSame('Dlouhá 5', $crawler->filter('input[name="delivery_form[street]"]')->attr('value'));
        $this->chooseDate(self::shopDay(3));
    }

    public function testBoxxiOutageDoesNotStopAnOrderWithAChosenDate(): void
    {
        $this->queueCoolBalikAreas();
        $this->addToCart(self::MEAT, '4');
        $this->submitDeliveryAddress(self::ZIP_COOL_BALIK, city: 'Brno');
        $tuesday = self::shopDay(2);
        $this->chooseDate($tuesday);
        self::forgetCoolBalikAreas();
        HttpMock::queue(new MockResponse('', ['http_code' => 503]));

        // Another date can not be checked
        foreach (['/objednavka/datum-objednavky', '/objednavka/vybrat-datum/' . $tuesday->modify('+7 days')->format('Y-m-d')] as $url) {
            $this->client->request('GET', $url);
            $this->assertRedirectsTo('/objednavka/zpusob-doruceni');
            $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            $this->assertFlash('warning', 'nedaří ověřit, kdy na vaši adresu rozvážíme');
        }

        $this->submitContactInfo(['payByCard' => '0']);
        $this->assertLiveRedirect('/objednavka/rekapitulace');
        $this->client->request('GET', '/objednavka/rekapitulace');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/dekujeme-za-objednavku');

        self::assertSame(
            ['place_id' => self::PLACE_COOL_BALIK, 'date' => $tuesday->format('Y-m-d')],
            self::only($this->lastOrder(), 'place_id', 'date'),
        );
        self::assertCount(2, HttpMock::requests());
    }

    /**
     * SUSPECTED BUG: the address of an abandoned home delivery stays in the session when the customer changes to pickup,
     * so it gets into the pickup order.
     */
    public function testPickupAfterDeliveryKeepsTheDeliveryAddress(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->submitDeliveryAddress(self::ZIP_OWN_DELIVERY);
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo(['payByCard' => '1']);

        $this->client->request('GET', '/objednat');

        self::assertSame([
            'place_id' => self::PLACE_SHOP,
            'pay_by_card' => 1,
            'delivery_street' => 'Dlouhá 5',
            'delivery_city' => 'Ostrava',
            'delivery_postal_code' => '70030',
            'price_total' => 289.0, // no fees
        ], self::only($this->lastOrder(), 'place_id', 'pay_by_card', 'delivery_street', 'delivery_city', 'delivery_postal_code', 'price_total'));
    }

    public function testCouponBeforeDiscountPriceIncludesTheFees(): void
    {
        $this->insertCoupon('SLEVA10', 10);
        $this->addToCart(self::MEAT, '4');
        $this->useCoupon('SLEVA10');
        $this->submitDeliveryAddress(self::ZIP_OWN_DELIVERY);
        $this->chooseDate(self::shopDay(3));
        $this->submitContactInfo(['payByCard' => '0']);

        $this->client->request('GET', '/objednat');

        self::assertSame(
            ['price_total' => 1270.0, 'price_total_before_discount' => 1386.0], // 4 * 260 + 230, 4 * 289 + 230
            self::only($this->lastOrder(), 'price_total', 'price_total_before_discount'),
        );
    }
}
