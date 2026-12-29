<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Checkout;

use CeskaKruta\Web\Tests\Support\HttpMock;
use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

/**
 * Checkout with pickup in a shop: cart → place → date → contact info → recapitulation → /objednat.
 */
final class PickupOrderTest extends ShopWebTestCase
{
    public function testGuestOrderIsSavedAndMailed(): void
    {
        $tuesday = self::shopDay(2);
        $this->addToCart(self::HAM, '3');
        $this->addToCart(self::MEAT, '2', ['slice' => '1', 'pack' => '1']);
        $this->choosePickupPlace();
        $this->chooseDate($tuesday);
        $this->submitContactInfo();
        $this->assertLiveRedirect('/objednavka/rekapitulace');

        $crawler = $this->client->request('GET', '/objednavka/rekapitulace');
        self::assertResponseIsSuccessful();
        $recapitulation = self::text($crawler->filter('section.content-section')->first());
        foreach (['Osobní odběr Rychvald - Prodejna', 'Úterý - ' . $tuesday->format('d.m.Y'), 'Krůtí prsa: 2 kg', '860 Kč', 'Jana Nováková', 'jana@example.test', '+420777123456', 'Zvonit dvakrát'] as $expected) {
            self::assertStringContainsString($expected, $recapitulation);
        }
        self::assertCount(1, $crawler->filter('form[action="/objednat"] button'));

        $before = $this->ordersCount();
        $startedAt = date('Y-m-d H:i:s');
        $this->finishOrder();
        $this->assertRedirectsTo('/dekujeme-za-objednavku');

        self::assertSame($before + 1, $this->ordersCount());
        $order = $this->lastOrder();
        $orderId = self::intValue($order['id']);
        self::assertGreaterThanOrEqual($startedAt, $order['ins_dt']);
        self::assertLessThanOrEqual(date('Y-m-d H:i:s'), $order['ins_dt']);
        unset($order['id'], $order['ins_dt'], $order['upd_dt']);
        self::assertSame([
            'user_id' => null,
            'place_id' => self::PLACE_SHOP,
            'date' => $tuesday->format('Y-m-d'),
            'email' => 'jana@example.test',
            'phone' => '+420777123456',
            'name' => 'Jana Nováková',
            'pay_by_card' => 0,
            'delivery_street' => null,
            'delivery_city' => null,
            'delivery_postal_code' => null,
            'company_name' => null,
            'company_id' => null,
            'company_vat_id' => null,
            'invoicing_street' => null,
            'invoicing_city' => null,
            'invoicing_postal_code' => null,
            'note' => 'Zvonit dvakrát',
            'price_total' => 860.0, // 267 + 578 + 15 packing, no delivery and packing fee
            'pohoda_sync_dt' => null,
            'cool_balik_carrier_pickup_date' => null,
            'cool_balik_sync_dt' => null,
            'cool_balik_price' => null,
            'cool_balik_weight' => null,
            'cool_balik_box_count' => null,
            'boxxi_sync_dt' => null,
            'boxxi_weight' => null,
            'boxxi_shipment_number' => null,
            'source' => 'Web 2.0',
            'coupon_id' => null,
            'coupon_code' => null,
            'coupon_percent_value' => null,
            'price_total_before_discount' => null,
            'ins_process' => null,
            'ins_user_id' => null,
            'upd_process' => null,
            'upd_user_id' => null,
            'active_flag' => 1,
            'del_flag' => 0,
        ], $order);

        $items = $this->orderItems($orderId);
        $columns = ['product_id', 'product_tp_id', 'is_sliced', 'is_packed', 'amount', 'price_per_unit', 'price_packing', 'price_total', 'weight_from', 'weight_to', 'note', 'active_flag', 'del_flag'];
        self::assertSame([
            ['product_id' => self::HAM, 'product_tp_id' => null, 'is_sliced' => null, 'is_packed' => null, 'amount' => 3.0, 'price_per_unit' => 89, 'price_packing' => 0, 'price_total' => 267, 'weight_from' => null, 'weight_to' => null, 'note' => null, 'active_flag' => 1, 'del_flag' => 0],
            // Packing price is saved next to the line total, not in it
            ['product_id' => self::MEAT, 'product_tp_id' => null, 'is_sliced' => 1, 'is_packed' => 1, 'amount' => 2.0, 'price_per_unit' => 289, 'price_packing' => 15, 'price_total' => 578, 'weight_from' => null, 'weight_to' => null, 'note' => null, 'active_flag' => 1, 'del_flag' => 0],
        ], array_map(static fn (array $item): array => self::only($item, ...$columns), $items));

        // Shop first, then the customer
        $emails = $this->sentEmails();
        self::assertCount(2, $emails);
        self::assertSame(['orders', 'orders'], $this->chosenTransports());
        self::assertSame(['info@ceskakruta.cz', 'jana@example.test'], array_map(self::recipient(...), $emails));
        foreach ($emails as $email) {
            self::assertSame('Rekapitulace objednávky č. ' . $orderId, $email->getSubject());
            self::assertSame('objednavky@ceskakruta.cz', $email->getFrom()[0]->getAddress());
        }
        $shopMail = self::mailText($emails[0]);
        self::assertStringContainsString('Objednávka č. ' . $orderId . ' Osobní odběr: Rychvald - Prodejna Datum: Úterý - ' . $tuesday->format('d.m.Y'), $shopMail);
        self::assertStringContainsString('Jméno a příjmení: Jana Nováková E-mail: jana@example.test Telefon: +420777123456 Poznámka: Zvonit dvakrát', $shopMail);
        // A table per product type, meat first (not the order of adding)
        self::assertStringEndsWith(
            'Krůtí prsa 2 kg Ano (+15 Kč) Ano 289 Kč/kg 578 Kč Zboží Množství Vakuovat Nakrájet Kč Celkem Kč Krůtí šunka 3 ks - - 89 Kč/ks 267 Kč Orientační cena celkem: 860 Kč',
            $shopMail,
        );
        $customerMail = self::mailText($emails[1]);
        self::assertStringContainsString('Potvrzení přijetí objednávky č. ' . $orderId, $customerMail);
        self::assertStringContainsString('Osobní odběr: Rychvald - Prodejna', $customerMail);
        self::assertStringContainsString('Otevírací doba Po-Pá 8-16', $customerMail);
        self::assertStringContainsString('Krůtí prsa + Vakuovat (+15 Kč) + Nakrájet 2 kg 289 Kč/kg 578 Kč', $customerMail);
        self::assertStringContainsString('Orientační cena celkem: 860 Kč', $customerMail);

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Vaše objednávka dostala číslo ' . $orderId, self::text($crawler->filter('section.content-section')));

        self::assertSame([], HttpMock::requests());
    }

    public function testCartIsEmptyAfterTheOrderAndItCanNotBeRepeated(): void
    {
        $this->prepareOrder();
        $this->finishOrder();
        $this->assertRedirectsTo('/dekujeme-za-objednavku');
        $orders = $this->ordersCount();

        self::assertSame([], $this->cartLines());
        $this->finishOrder();
        $this->assertRedirectsTo('/dekujeme-za-objednavku');
        self::assertSame($orders, $this->ordersCount());

        // Contact info and the place stay for the next order, the date does not
        $this->addToCart(self::MEAT, '1');
        $crawler = $this->client->request('GET', '/objednavka/kontaktni-udaje');
        self::assertSame('jana@example.test', $crawler->filter('input[name="order_form[email]"]')->attr('value'));
        $this->finishOrder();
        $this->assertRedirectsTo('/nakupni-kosik');
        $this->chooseDate(self::shopDay(5));
        $this->finishOrder();
        $this->assertRedirectsTo('/dekujeme-za-objednavku');
        self::assertSame($orders + 1, $this->ordersCount());
    }

    public function testIncompleteCheckoutIsSentBackToTheCart(): void
    {
        $orders = $this->ordersCount();
        $assertRefused = function (string $missing) use ($orders): void {
            $this->client->request('GET', '/objednavka/rekapitulace');
            self::assertSame('/nakupni-kosik', $this->location(), $missing);
            $this->finishOrder();
            self::assertSame('/nakupni-kosik', $this->location(), $missing);
            self::assertSame($orders, $this->ordersCount());
        };

        $assertRefused('nothing');
        $this->choosePickupPlace();
        $this->submitContactInfo();
        $this->assertLiveRedirect('/objednavka/kontaktni-udaje');
        $assertRefused('no item and date');
        $this->chooseDate(self::shopDay(2));
        $assertRefused('no item');
        $this->addToCart(self::MEAT, '1');

        $this->finishOrder();
        $this->assertRedirectsTo('/dekujeme-za-objednavku');
    }

    /**
     * @param array<string, scalar|null> $values
     */
    #[DataProvider('invalidContactInfo')]
    public function testContactInfoValidation(array $values, string $message): void
    {
        $this->prepareOrder(contactInfo: false);

        $crawler = $this->submitContactInfo($values);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, self::text($crawler));
        $this->finishOrder();
        $this->assertRedirectsTo('/nakupni-kosik');
    }

    /**
     * @return \Generator<string, array{array<string, scalar|null>, string}>
     */
    public static function invalidContactInfo(): \Generator
    {
        yield 'no name' => [['name' => ''], 'Tato hodnota nesmí být prázdná.'];
        yield 'bad e-mail' => [['email' => 'jana(at)example.test'], 'Tato hodnota není platná e-mailová adresa.'];
        yield 'e-mail refused by the mailer' => [['email' => 'jan.@seznam.cz'], 'Tato hodnota není platná e-mailová adresa.'];
        yield 'e-mail with accents' => [['email' => 'jaňa@example.test'], 'Tato hodnota není platná e-mailová adresa.'];
        yield 'bad phone' => [['phone' => '777-123-456'], 'Telefonní číslo musí mít formát "+420123456789".'];
    }

    /**
     * SUSPECTED BUG: the required agreement with the terms is not validated on the server (unmapped field without a constraint).
     */
    public function testTermsAgreementIsNotCheckedOnTheServer(): void
    {
        $this->prepareOrder(contactInfo: false);

        $this->submitContactInfo(['termsAgreement' => null]);

        $this->assertLiveRedirect('/objednavka/rekapitulace');
    }

    /**
     * Consent has to be given by the customer, so the box must not be ticked in advance.
     */
    public function testNewsletterCheckboxStartsUnticked(): void
    {
        $this->prepareOrder(contactInfo: false);
        $crawler = $this->client->request('GET', '/objednavka/kontaktni-udaje');

        self::assertCount(1, $crawler->filter('input[name="order_form[subscribeToNewsletter]"]'));
        self::assertCount(0, $crawler->filter('input[name="order_form[subscribeToNewsletter]"][checked]'));
    }

    public function testTickedNewsletterCheckboxSubscribesOnce(): void
    {
        foreach (['jana@example.test', 'JANA@example.test'] as $email) {
            $this->prepareOrder(contactInfo: false);
            $crawler = $this->client->request('GET', '/objednavka/kontaktni-udaje');
            self::assertCount(0, $crawler->filter('input[name="order_form[subscribeToNewsletter]"][checked]'), 'The choice of the previous order is not kept.');
            $this->submitContactInfo(['email' => $email, 'subscribeToNewsletter' => '1']);
            self::assertSame($email === 'jana@example.test' ? [] : ['jana@example.test'], $this->newsletterEmails(), 'Subscribed by the order, not by the form.');

            $this->finishOrder();
            $this->assertRedirectsTo('/dekujeme-za-objednavku');
        }

        self::assertSame(['jana@example.test'], $this->newsletterEmails());
    }

    public function testUntickedNewsletterCheckboxDoesNotSubscribe(): void
    {
        $this->prepareOrder();

        $this->finishOrder();

        $this->assertRedirectsTo('/dekujeme-za-objednavku');
        self::assertSame([], $this->newsletterEmails());
    }

    #[DataProvider('undeliveredMails')]
    public function testOrderIsSavedAlsoWhenItsMailIsNotSent(string $recipient): void
    {
        $this->prepareOrder(contactInfo: false);
        $this->submitContactInfo(['subscribeToNewsletter' => '1']);
        $orders = $this->ordersCount();

        // The listener would not survive a reboot of the kernel before the request
        $this->client->disableReboot();
        self::getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, static function (MessageEvent $event) use ($recipient): void {
            if (!$event->isQueued() && str_ends_with($event->getEnvelope()->getRecipients()[0]->getAddress(), $recipient)) {
                throw new TransportException('The mail server does not answer');
            }
        });
        $this->finishOrder();
        $this->client->enableReboot();

        $this->assertRedirectsTo('/dekujeme-za-objednavku');
        self::assertSame($orders + 1, $this->ordersCount());
        self::assertSame(['jana@example.test'], $this->newsletterEmails());

        $page = self::text($this->client->request('GET', '/dekujeme-za-objednavku')->filter('section.content-section'));
        self::assertStringContainsString('číslo ' . self::intValue($this->lastOrder()['id']), $page);
        self::assertStringContainsString('objednávat znovu není potřeba', $page);
        self::assertStringNotContainsString('Rekapitulaci jsme Vám poslali', $page);

        // The cart is empty, the order can not be sent again
        $this->finishOrder();
        self::assertSame($orders + 1, $this->ordersCount());

        // The message belongs to that order only
        $this->prepareOrder();
        $this->finishOrder();
        self::assertStringContainsString('Rekapitulaci jsme Vám poslali', self::text($this->client->request('GET', '/dekujeme-za-objednavku')->filter('section.content-section')));
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function undeliveredMails(): \Generator
    {
        yield 'to the customer' => ['jana@example.test'];
        yield 'none is sent' => [''];
    }

    public function testCustomerGetsTheirMailAlsoWhenTheOneForTheStaffIsRefused(): void
    {
        self::assertSame(['info@ceskakruta.cz', 'jana@example.test'], $this->attemptedMails(new UnexpectedResponseException('Mailbox full', 552)));
    }

    public function testNoOtherMailIsTriedWhenTheMailServerDoesNotAnswer(): void
    {
        self::assertSame(['info@ceskakruta.cz'], $this->attemptedMails(new TransportException('Connection timed out')));
    }

    /**
     * @return list<string>
     */
    private function attemptedMails(TransportException $failureOfTheFirst): array
    {
        $this->prepareOrder();
        $orders = $this->ordersCount();
        $attempted = new \ArrayObject();

        $this->client->disableReboot();
        self::getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, static function (MessageEvent $event) use ($attempted, $failureOfTheFirst): void {
            $attempted[] = $event->getEnvelope()->getRecipients()[0]->getAddress();

            if (count($attempted) === 1) {
                throw $failureOfTheFirst;
            }
        });
        $this->finishOrder();

        $this->assertRedirectsTo('/dekujeme-za-objednavku');
        self::assertSame($orders + 1, $this->ordersCount());

        return array_values($attempted->getArrayCopy());
    }

    /**
     * @return list<mixed>
     */
    private function newsletterEmails(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT email FROM newsletter WHERE email = \'jana@example.test\' AND active_flag = 1 AND del_flag = 0');
    }

    public function testLoggedCustomerGetsTheOrderInTheirHistory(): void
    {
        $this->login();
        $this->prepareOrder(contactInfo: false);
        $crawler = $this->client->request('GET', '/objednavka/kontaktni-udaje');
        self::assertSame('Zákazník Testovací', $crawler->filter('input[name="order_form[name]"]')->attr('value'));
        self::assertSame(self::CUSTOMER_EMAIL, $crawler->filter('input[name="order_form[email]"]')->attr('value'));
        self::assertSame('+420222222222', $crawler->filter('input[name="order_form[phone]"]')->attr('value'));

        // The order keeps the submitted e-mail, not the one of the account
        $this->submitContactInfo();
        $this->finishOrder();

        $order = $this->lastOrder();
        self::assertSame(self::CUSTOMER_ID, $order['user_id']);
        self::assertSame('jana@example.test', $order['email']);
        $crawler = $this->client->request('GET', '/uzivatel/objednavky');
        self::assertStringContainsString('Číslo: ' . self::intValue($order['id']), self::text($crawler->filter('section.content-section')));
    }

    public function testEmptyNoteIsSavedAsEmptyString(): void
    {
        $this->prepareOrder(contactInfo: false);
        $this->submitContactInfo(['note' => '']);

        $this->finishOrder();

        self::assertSame('', $this->lastOrder()['note']);
        self::assertStringContainsString('Poznámka: -', self::mailText($this->sentEmails()[1]));
    }

    public function testCouponIsSavedWithThePriceBeforeDiscount(): void
    {
        $couponId = $this->insertCoupon('Sleva10', 10);
        $this->addToCart(self::MEAT, '1.5');
        $this->useCoupon('SLEVA10');
        $this->prepareOrder(product: null);

        $this->client->request('GET', '/objednavka/rekapitulace');
        self::assertResponseIsSuccessful();
        $this->finishOrder();

        $order = $this->lastOrder();
        self::assertSame([
            'price_total' => 390.0,
            'coupon_id' => $couponId,
            'coupon_code' => 'Sleva10', // as stored, not as typed
            'coupon_percent_value' => 10,
            // SUSPECTED BUG: 433.5 is truncated here (CartService::totalItemsPriceWithoutDiscount), rounded to 434 everywhere else
            'price_total_before_discount' => 433.0,
        ], self::only($order, 'price_total', 'coupon_id', 'coupon_code', 'coupon_percent_value', 'price_total_before_discount'));
        $item = $this->orderItems(self::intValue($order['id']))[0];
        self::assertSame(['price_per_unit' => 260, 'price_total' => 390], self::only($item, 'price_per_unit', 'price_total'));
        self::assertStringContainsString('Slevový kód: Sleva10 Sleva: -10% Před slevou: 433 Kč Orientační cena celkem: 390 Kč', self::mailText($this->sentEmails()[1]));

        // The coupon is gone from the next cart
        $this->addToCart(self::MEAT, '1');
        self::assertSame(289, $this->cartTotal());
    }

    /**
     * @param array<string, scalar> $change
     */
    #[DataProvider('invalidatedCoupons')]
    public function testInvalidatedCouponIsRefusedByTheRecapitulationAndByTheOrder(array $change, string $type, string $message, bool $isRemoved): void
    {
        $couponId = $this->insertCoupon('SLEVA10', 10);
        $this->addToCart(self::MEAT, '1');
        $this->useCoupon('SLEVA10');
        $this->prepareOrder(product: null);
        $this->connection()->update('coupon', $change, ['id' => $couponId]);
        $this->connection()->update('"order"', ['coupon_id' => $couponId], ['id' => 1]);
        $orders = $this->ordersCount();

        $this->finishOrder();
        self::assertCount(0, $this->sentEmails());
        $this->assertRedirectsTo('/objednavka/rekapitulace');
        $this->client->followRedirect();
        $this->assertRedirectsTo('/nakupni-kosik');
        $crawler = $this->client->followRedirect();
        $this->assertFlash($type, $message);
        self::assertSame($orders, $this->ordersCount());
        self::assertSame($isRemoved ? null : 'SLEVA10', $crawler->filter('input[name="coupon_form[code]"]')->attr('value'));

        // The cart is kept, the order can be finished without the coupon
        if (!$isRemoved) {
            $this->useCoupon('');
        }

        $this->client->request('GET', '/objednavka/rekapitulace');
        self::assertResponseIsSuccessful();
        $this->finishOrder();
        $this->assertRedirectsTo('/dekujeme-za-objednavku');
        self::assertSame(['price_total' => 289.0, 'coupon_id' => null], self::only($this->lastOrder(), 'price_total', 'coupon_id'));
    }

    /**
     * @return \Generator<string, array{array<string, scalar>, string, string, bool}>
     */
    public static function invalidatedCoupons(): \Generator
    {
        yield 'expired' => [['until_date' => '2020-01-01'], 'danger', 'tento slevový kód již neplatí. Odebrali jsme ho z košíku', true];
        yield 'only for earlier deliveries' => [['delivery_until_date' => '2020-01-01'], 'warning', 'lze použít pouze na objednávky do 01.01.2020', false];
        yield 'used up' => [['usage_limit' => 1], 'danger', 'tento slevový kód byl již použit/vyčerpán. Odebrali jsme ho z košíku', true];
    }

    public function testTurkeyIsSavedWithItsWeights(): void
    {
        $tuesday = self::shopDay(2);
        $this->insertColdCalendar((int) $tuesday->format('Y'), (int) $tuesday->format('W'), 6.5, 8);
        $this->client->request('POST', '/nase-nabidka/kruty-a-krocani?productId=' . self::TURKEY_HALF, [
            'add_to_cart_form' => ['_token' => 'csrf-token', 'productId' => (string) self::TURKEY_HALF, 'quantity' => '2', 'week' => $tuesday->format('W'), 'year' => $tuesday->format('Y')],
        ]);
        $this->prepareOrder(product: null);

        $this->finishOrder();

        // Half: 3.25 - 4 kg, 127 * 3.625 = 460.375 → 460 per piece
        $order = $this->lastOrder();
        self::assertSame(920.0, $order['price_total']);
        self::assertSame([
            'product_id' => self::TURKEY_HALF,
            'product_tp_id' => 1,
            'amount' => 2.0,
            'price_per_unit' => 460,
            'price_packing' => 0,
            'price_total' => 920,
            'weight_from' => 3.25,
            'weight_to' => 4.0,
        ], self::only($this->orderItems(self::intValue($order['id']))[0], 'product_id', 'product_tp_id', 'amount', 'price_per_unit', 'price_packing', 'price_total', 'weight_from', 'weight_to'));
        self::assertStringContainsString('Půlka krůty bez drobů 2 ks 3.25 až 4kg 460 Kč/ks 920 Kč', self::mailText($this->sentEmails()[1]));
    }

    /**
     * `order_item.price_total` is an integer, OrderService rounds `price * quantity` half away from zero (as MariaDB did).
     * PostgreSQL would refuse '433.5' for an integer column or round a float8 half to even (44.5 → 44, 144.5 → 144).
     */
    #[DataProvider('fractionalLines')]
    public function testFractionalLineTotalIsRoundedHalfUp(int $productId, string $quantity, float $amount, float $exact, int $stored): void
    {
        $this->addToCart($productId, $quantity);
        $this->prepareOrder(product: null);

        $this->finishOrder();
        $this->assertRedirectsTo('/dekujeme-za-objednavku');

        $order = $this->lastOrder();
        $item = $this->orderItems(self::intValue($order['id']))[0];
        self::assertSame($amount, $item['amount']);
        self::assertEqualsWithDelta($exact, self::intValue($item['price_per_unit']) * $amount, 0.0001);
        self::assertSame($stored, $item['price_total']);
        self::assertSame((float) $stored, $order['price_total']);
    }

    /**
     * @return \Generator<string, array{int, string, float, float, int}>
     */
    public static function fractionalLines(): \Generator
    {
        yield '.5 to even' => [self::MEAT, '1.5', 1.5, 433.5, 434];
        yield '.5 above an even number' => [self::HAM, '0.5', 0.5, 44.5, 45];
        yield '.5 above an even number, meat' => [self::MEAT, '0.5', 0.5, 144.5, 145];
        yield '.5 to even, ham' => [self::HAM, '2.5', 2.5, 222.5, 223];
        yield '.25 down' => [self::MEAT, '0.25', 0.25, 72.25, 72];
        yield '.75 up' => [self::MEAT, '0.75', 0.75, 216.75, 217];
        yield 'just below a half' => [self::MEAT, '1.17', 1.17, 338.13, 338];
        yield 'quantity not exact in binary' => [self::MEAT, '0.7', 0.7, 202.3, 202];
    }

    /**
     * Each line is rounded on its own in PHP and in the database, so the sum of the lines equals the order total.
     */
    public function testSumOfFractionalLinesEqualsTheOrderTotal(): void
    {
        $this->addToCart(self::MEAT, '0.5');
        $this->addToCart(self::MEAT, '1.5', ['slice' => '1']);
        $this->addToCart(self::HAM, '0.5');
        $this->prepareOrder(product: null);

        $this->finishOrder();

        $order = $this->lastOrder();
        $totals = array_column($this->orderItems(self::intValue($order['id'])), 'price_total');
        self::assertSame([145, 434, 45], $totals);
        self::assertSame(624.0, $order['price_total']);
    }

    /**
     * Everything needed before /objednat: item, place, date and contact info.
     */
    private function prepareOrder(null|int $product = self::MEAT, bool $contactInfo = true): void
    {
        if ($product !== null) {
            $this->addToCart($product, '1');
        }

        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));

        if ($contactInfo) {
            $this->submitContactInfo();
            $this->assertLiveRedirect('/objednavka/rekapitulace');
        }
    }
}
