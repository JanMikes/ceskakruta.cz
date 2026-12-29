<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\RecurringOrder;

use CeskaKruta\Web\Tests\Support\HttpMock;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * GET /cron/recurring-order-trigger creates orders from the recurring ones after their deadline.
 */
final class RecurringOrderTriggerTest extends RecurringOrderTestCase
{
    private const AFTER_DEADLINE = '2041-03-10 12:30:00';

    public function testCreatesOrderAndMails(): void
    {
        $userId = $this->insertUser('firma', [
            'company_name' => 'Řeznictví s.r.o.',
            'company_id' => '12345678',
            'company_vat_id' => 'CZ12345678',
            'invoicing_street' => 'Fakturační 9',
            'invoicing_city' => 'Brno',
            'invoicing_zip' => '60200',
        ]);
        $recurringId = $this->insertRecurringOrder($userId, items: [
            self::HAM => 3.0,
            self::MEAT => [
                'packages' => '[{"sizeG":500,"amount":3},{"sizeG":1000,"amount":1}]',
                'other_package_size_amount' => 0.5,
                'is_sliced' => 1,
                'is_packed' => 1,
                'note' => 'Na řízky',
            ],
        ]);
        // One-time items: more of the meat and a new product
        $this->insertItem('recurring_order_extra_item', $recurringId, self::MEAT, ['packages' => '[{"sizeG":500,"amount":2}]', 'note' => 'navíc']);
        $this->insertItem('recurring_order_extra_item', $recurringId, 3001, 1.5);
        $this->freezeTime(self::AFTER_DEADLINE);

        $startedAt = date('Y-m-d H:i:s');
        self::assertSame([$recurringId], $this->trigger());

        $orders = $this->ordersOfUser($userId);
        self::assertCount(1, $orders);
        $order = $orders[0];
        self::assertSame([
            'place_id' => self::PLACE_OWN_DELIVERY,
            'date' => '2041-03-12',
            'email' => 'firma@recurring.test',
            'phone' => '+420600111222',
            'name' => 'firma',
            'pay_by_card' => 1,
            'delivery_street' => 'Hlavní 1',
            'delivery_city' => 'Ostrava',
            'delivery_postal_code' => '70030',
            'company_name' => 'Řeznictví s.r.o.',
            'company_id' => '12345678',
            'company_vat_id' => 'CZ12345678',
            'invoicing_street' => 'Fakturační 9',
            'invoicing_city' => 'Brno',
            'invoicing_postal_code' => '60200',
            'note' => 'Opakovaná objednávka',
            // 4 * 289 + 15 packing, 298.5 → 299, 267, 35 + 195 fees
            'price_total' => 1967.0,
            'source' => 'Opakovaná objednávka',
            'coupon_id' => null,
            'price_total_before_discount' => null,
        ], self::only(
            $order,
            'place_id', 'date', 'email', 'phone', 'name', 'pay_by_card', 'delivery_street', 'delivery_city', 'delivery_postal_code',
            'company_name', 'company_id', 'company_vat_id', 'invoicing_street', 'invoicing_city', 'invoicing_postal_code',
            'note', 'price_total', 'source', 'coupon_id', 'price_total_before_discount',
        ));
        // The date of creation is the real time, not the injected clock
        self::assertGreaterThanOrEqual($startedAt, $order['ins_dt']);

        // Sorted by product type and `order`; the extra quantity is merged with the regular item incl. its options
        $orderId = self::intValue($order['id']);
        self::assertSame([
            // force_packing = 1 is ignored, see testForcedPackingIsIgnored()
            ['product_id' => 3001, 'is_sliced' => 0, 'is_packed' => 0, 'amount' => 1.5, 'price_per_unit' => 199, 'price_packing' => 20, 'price_total' => 299, 'note' => ''],
            ['product_id' => self::MEAT, 'is_sliced' => 1, 'is_packed' => 1, 'amount' => 4.0, 'price_per_unit' => 289, 'price_packing' => 15, 'price_total' => 1156, 'note' => 'Na řízky | navíc | Balení 0.5 kg: 5x, Balení 1 kg: 1x, Jiné: 0.5 kg'],
            ['product_id' => self::HAM, 'is_sliced' => 0, 'is_packed' => 0, 'amount' => 3.0, 'price_per_unit' => 89, 'price_packing' => 0, 'price_total' => 267, 'note' => ''],
        ], array_map(
            static fn (array $item): array => self::only($item, 'product_id', 'is_sliced', 'is_packed', 'amount', 'price_per_unit', 'price_packing', 'price_total', 'note'),
            $this->orderItems($orderId),
        ));

        $emails = $this->sentEmails();
        self::assertSame(['info@ceskakruta.cz', 'firma@recurring.test'], array_map(self::recipient(...), $emails));
        self::assertSame(['orders', 'orders'], $this->chosenTransports());
        foreach ($emails as $email) {
            self::assertSame('Rekapitulace objednávky č. ' . $orderId, $email->getSubject());
        }
        $customerMail = self::mailText($emails[1]);
        self::assertStringContainsString('Datum: Úterý - 12.03.2041', $customerMail);
        self::assertStringContainsString('Řeznictví s.r.o.', $customerMail);
        self::assertStringNotContainsString('Orientační cena', $customerMail, 'No prices in mails of recurring orders.');
        self::assertStringNotContainsString('Kč', $customerMail);

        // One-time items are deleted, the regular ones stay
        self::assertSame('2041-03-10 12:30:00', $this->recurringOrder($recurringId)['last_ordered_at']);
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM recurring_order_extra_item WHERE order_id = :id', ['id' => $recurringId]));
        self::assertSame(2, $this->fetchInt('SELECT COUNT(*) FROM recurring_order_item WHERE order_id = :id', ['id' => $recurringId]));
    }

    #[DataProvider('dueWindow')]
    public function testDueWindowIs24HoursAfterTheDeadline(string $now, bool $due): void
    {
        $id = $this->insertRecurringOrder($this->insertUser('okno'));
        $this->freezeTime($now);

        self::assertSame($due ? [$id] : [], $this->trigger());
    }

    /**
     * @return \Generator<string, array{string, bool}>
     */
    public static function dueWindow(): \Generator
    {
        yield 'days before' => ['2041-03-08 12:30:00', false];
        yield 'exactly at the deadline' => ['2041-03-10 12:00:00', false];
        yield 'a second after' => ['2041-03-10 12:00:01', true];
        yield 'last second' => ['2041-03-11 11:59:59', true];
        yield 'exactly 24 hours after' => ['2041-03-11 12:00:00', false];
        yield 'on the day of delivery' => ['2041-03-12 08:00:00', false];
        yield 'week later' => ['2041-03-17 12:30:00', true];
        yield 'delivery on New Year\'s Eve' => ['2041-12-29 12:30:00', true]; // Tuesday 2041-12-31
        yield 'first delivery of the year' => ['2042-01-05 12:30:00', true]; // Tuesday 2042-01-07
    }

    /**
     * SUSPECTED BUG: the deadline is always the one of the *next* delivery day and today does not count, so on the day of
     * delivery it jumps a week ahead. With "1 day before, 23:59" (place 22, all wholesale customers in the fixtures) the
     * 24-hour window shrinks to the last minute of the day before.
     */
    public function testWindowEndsAtMidnightBeforeTheDelivery(): void
    {
        $userId = $this->insertUser('velkoobchod', ['preferred_place_id' => 22]);
        $id = $this->insertRecurringOrder($userId);

        $this->freezeTime('2041-03-11 23:58:59');
        self::assertSame([], $this->trigger());
        $this->freezeTime('2041-03-12 00:00:00');
        self::assertSame([], $this->trigger());
        $this->freezeTime('2041-03-12 09:00:00');
        self::assertSame([], $this->trigger());

        $this->freezeTime('2041-03-11 23:59:30');
        self::assertSame([$id], $this->trigger());
        self::assertSame(22, $this->ordersOfUser($userId)[0]['place_id']);
    }

    public function testSecondCallDoesNotCreateAnotherOrder(): void
    {
        $userId = $this->insertUser('dvakrat');
        $id = $this->insertRecurringOrder($userId);

        $this->freezeTime(self::AFTER_DEADLINE);
        self::assertSame([$id], $this->trigger());
        self::assertCount(2, $this->sentEmails());
        self::assertSame([], $this->trigger());
        self::assertCount(2, $this->sentEmails(), 'No other e-mail (e-mails of all requests of the test are counted).');
        $this->freezeTime('2041-03-11 11:00:00');
        self::assertSame([], $this->trigger());
        self::assertCount(1, $this->ordersOfUser($userId));

        // Next week again
        $this->freezeTime('2041-03-17 12:30:00');
        self::assertSame([$id], $this->trigger());
        self::assertSame(['2041-03-12', '2041-03-19'], array_column($this->ordersOfUser($userId), 'date'));
    }

    /**
     * PostgreSQL would put NULL last in `ORDER BY last_ordered_at ASC`, so the query says it explicitly.
     */
    public function testAtMostFivePerRunNeverOrderedFirstThenTheOldest(): void
    {
        $expected = [];
        // Inserted in another order than they are processed in
        foreach (['2041-03-05 12:30:00', null, '2041-02-05 12:30:00', '2041-03-03 12:30:00', null, '2040-01-01 00:00:00', '2041-01-01 00:00:00'] as $i => $lastOrderedAt) {
            $expected[(string) $lastOrderedAt][] = $this->insertRecurringOrder($this->insertUser('zakaznik' . $i), lastOrderedAt: $lastOrderedAt);
        }
        $this->freezeTime(self::AFTER_DEADLINE);

        $firstRun = $this->trigger();
        self::assertCount(5, $firstRun);
        self::assertEqualsCanonicalizing($expected[''], array_slice($firstRun, 0, 2));
        self::assertSame(
            [...$expected['2040-01-01 00:00:00'], ...$expected['2041-01-01 00:00:00'], ...$expected['2041-02-05 12:30:00']],
            array_slice($firstRun, 2),
        );

        self::assertSame([...$expected['2041-03-03 12:30:00'], ...$expected['2041-03-05 12:30:00']], $this->trigger());
        self::assertSame([], $this->trigger());
    }

    public function testSkippedOrderIsNotCreated(): void
    {
        $skipped = $this->insertUser('preskoceny');
        $skippedId = $this->insertRecurringOrder($skipped);
        $this->connection()->insert('recurring_order_skip', ['user_id' => $skipped, 'day_of_week' => self::TUESDAY, 'skip_until' => '2041-03-12 00:00:00']);
        $other = $this->insertRecurringOrder($this->insertUser('jiny'));

        $this->freezeTime(self::AFTER_DEADLINE);
        self::assertSame([$other], $this->trigger());
        self::assertSame([], $this->ordersOfUser($skipped));
        self::assertNull($this->recurringOrder($skippedId)['last_ordered_at']);

        // Only that one delivery
        $this->freezeTime('2041-03-17 12:30:00');
        self::assertEqualsCanonicalizing([$skippedId, $other], $this->trigger());
    }

    /**
     * SUSPECTED BUG: the limit of 5 is applied before the skipped orders are left out (and before the check of the
     * address, see the next test), so 5 of them block everybody else for the whole window.
     */
    public function testFiveSkippedOrdersBlockTheOthers(): void
    {
        foreach (range(1, 5) as $i) {
            $userId = $this->insertUser('preskoceny' . $i);
            $this->insertRecurringOrder($userId);
            $this->connection()->insert('recurring_order_skip', ['user_id' => $userId, 'day_of_week' => self::TUESDAY, 'skip_until' => '2041-03-12 00:00:00']);
        }
        $waiting = $this->insertUser('cekajici');
        $this->insertRecurringOrder($waiting, lastOrderedAt: '2041-03-03 12:30:00');
        $this->freezeTime(self::AFTER_DEADLINE);

        self::assertSame([], $this->trigger());
        self::assertSame([], $this->trigger());
        self::assertSame([], $this->ordersOfUser($waiting));
    }

    /**
     * SUSPECTED BUG: without a complete delivery address (here the phone is missing) no order is created, but the response
     * lists it as done and nobody is told. `last_ordered_at` stays, so it takes one of the 5 places in every run.
     */
    public function testUserWithoutAddressIsReportedButNothingIsCreated(): void
    {
        $userId = $this->insertUser('bezadresy', ['phone' => null]);
        $id = $this->insertRecurringOrder($userId);
        $this->freezeTime(self::AFTER_DEADLINE);

        self::assertSame([$id], $this->trigger());
        self::assertCount(0, $this->sentEmails());
        self::assertSame([], $this->ordersOfUser($userId));
        self::assertNull($this->recurringOrder($id)['last_ordered_at']);
        self::assertSame([$id], $this->trigger());
    }

    /**
     * SUSPECTED BUG: one deactivated (or deleted) customer with a recurring order of any day stops the cron for everybody.
     * UserNotRegistered is a security exception, so the firewall even answers with a redirect to the login page, not an error.
     */
    #[DataProvider('unusableUsers')]
    public function testDeactivatedUserStopsTheWholeRun(int $active, int $deleted): void
    {
        $this->insertRecurringOrder($this->insertUser('zruseny', ['active_flag' => $active, 'del_flag' => $deleted]), self::FRIDAY, '2041-03-05 00:00:00');
        $good = $this->insertUser('dobry');
        $this->insertRecurringOrder($good);
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->client->request('GET', '/cron/recurring-order-trigger');

        $this->assertRedirectsTo('/prihlaseni');
        self::assertSame([], $this->ordersOfUser($good));
    }

    /**
     * @return \Generator<string, array{int, int}>
     */
    public static function unusableUsers(): \Generator
    {
        yield 'deactivated' => [0, 0];
        yield 'deleted' => [1, 1];
    }

    /**
     * SUSPECTED BUG: a customer without a preferred place stops the cron for everybody too. Here it is a failed assert()
     * (`zend.assertions = 1` in .docker/php.ini), with assertions off it would be a TypeError of the next call.
     */
    public function testUserWithoutPreferredPlaceStopsTheWholeRun(): void
    {
        $this->insertRecurringOrder($this->insertUser('bezmista', ['preferred_place_id' => null]), self::FRIDAY, '2041-03-05 00:00:00');
        $good = $this->insertUser('dobry');
        $this->insertRecurringOrder($good);
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->client->request('GET', '/cron/recurring-order-trigger');

        self::assertResponseStatusCodeSame(500);
        self::assertSame([], $this->ordersOfUser($good));
    }

    /**
     * Each order has its own transaction: those before a failure stay, the failed one and all after it are not created.
     */
    public function testFailureInTheMiddleKeepsTheOrdersBeforeIt(): void
    {
        // Preferred place is a shop, so the delivery is looked up by the postal code, i.e. in Boxxi which is down
        $this->connection()->update('place', ['allow_order_day_2_days_before' => 2, 'allow_order_day_2_time' => '12:00:00'], ['id' => self::PLACE_SHOP]);
        HttpMock::queue(new MockResponse('', ['http_code' => 503]));
        $first = $this->insertUser('prvni');
        $failing = $this->insertUser('padajici', ['preferred_place_id' => self::PLACE_SHOP, 'delivery_zip' => '60200']);
        $last = $this->insertUser('posledni');
        $this->insertRecurringOrder($first);
        $failingId = $this->insertRecurringOrder($failing, lastOrderedAt: '2041-03-01 00:00:00');
        $this->insertRecurringOrder($last, lastOrderedAt: '2041-03-02 00:00:00');
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->client->request('GET', '/cron/recurring-order-trigger');

        self::assertResponseStatusCodeSame(500);
        self::assertCount(1, HttpMock::requests(), 'The error is the answer of Boxxi.');
        self::assertCount(1, $this->ordersOfUser($first));
        self::assertSame([], $this->ordersOfUser($failing));
        self::assertSame('2041-03-01 00:00:00', $this->recurringOrder($failingId)['last_ordered_at']);
        self::assertSame([], $this->ordersOfUser($last));
    }

    public function testShopAsPreferredPlaceIsReplacedByTheDeliveryOfThePostalCode(): void
    {
        $this->connection()->update('place', ['allow_order_day_2_days_before' => 2, 'allow_order_day_2_time' => '12:00:00'], ['id' => self::PLACE_SHOP]);
        $this->queueCoolBalikAreas();
        $own = $this->insertUser('vlastni', ['preferred_place_id' => self::PLACE_SHOP]);
        $coolBalik = $this->insertUser('coolbalik', ['preferred_place_id' => self::PLACE_SHOP, 'delivery_zip' => '60200']);
        // SUSPECTED BUG: with the space (allowed by the profile form) CoolBalikDelivery does not recognise the postal code,
        // the order is then made for the shop itself although it has a delivery address
        $withSpace = $this->insertUser('smezerou', ['preferred_place_id' => self::PLACE_SHOP, 'delivery_zip' => '602 00']);
        foreach ([$own, $coolBalik, $withSpace] as $userId) {
            $this->insertRecurringOrder($userId);
        }
        $this->freezeTime(self::AFTER_DEADLINE);

        self::assertCount(3, $this->trigger());

        self::assertSame(self::PLACE_OWN_DELIVERY, $this->ordersOfUser($own)[0]['place_id']);
        self::assertSame(self::PLACE_COOL_BALIK, $this->ordersOfUser($coolBalik)[0]['place_id']);
        self::assertSame(self::PLACE_SHOP, $this->ordersOfUser($withSpace)[0]['place_id']);
    }

    /**
     * Same rounding of `order_item.price_total` as in the checkout (PickupOrderTest), but another INSERT: OrderService::createOrder().
     */
    #[DataProvider('fractionalLines')]
    public function testFractionalLineTotalIsRoundedByTheDatabase(int $productId, float $amount, int $stored): void
    {
        $userId = $this->insertUser('desetiny');
        $this->insertRecurringOrder($userId, items: [$productId => $amount]);
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->trigger();

        $order = $this->ordersOfUser($userId)[0];
        self::assertSame($stored, $this->orderItems(self::intValue($order['id']))[0]['price_total']);
        self::assertSame($stored + 230.0, $order['price_total']);
    }

    /**
     * @return \Generator<string, array{int, float, int}>
     */
    public static function fractionalLines(): \Generator
    {
        yield '433.5' => [self::MEAT, 1.5, 434];
        yield '144.5' => [self::MEAT, 0.5, 145];
        yield '44.5' => [self::HAM, 0.5, 45];
        yield '72.25' => [self::MEAT, 0.25, 72];
        yield '216.75' => [self::MEAT, 0.75, 217];
    }

    /**
     * SUSPECTED BUG: the cart always packs products with `force_packing` and everything for a place with `force_packing`
     * (CoolBalík), the cron does not: the items are sent and charged as not packed.
     */
    public function testForcedPackingIsIgnored(): void
    {
        $this->connection()->update('place', ['allow_order_day_2_days_before' => 2, 'allow_order_day_2_time' => '12:00:00'], ['id' => self::PLACE_COOL_BALIK]);
        $this->queueCoolBalikAreas();
        $userId = $this->insertUser('baleni', ['preferred_place_id' => self::PLACE_COOL_BALIK, 'delivery_zip' => '60200']);
        $this->insertRecurringOrder($userId, items: [3001 => 1.0, self::MEAT => 1.0]);
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->trigger();

        $order = $this->ordersOfUser($userId)[0];
        self::assertSame(self::PLACE_COOL_BALIK, $order['place_id']);
        self::assertSame(199.0 + 289.0 + 230.0, $order['price_total']);
        self::assertSame([0, 0], array_column($this->orderItems(self::intValue($order['id'])), 'is_packed'));
    }

    public function testInactiveProductIsLeftOut(): void
    {
        $userId = $this->insertUser('neaktivni');
        $this->insertRecurringOrder($userId, items: [self::MEAT => 1.0, 102 => 5.0]);
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->trigger();

        $items = $this->orderItems(self::intValue($this->ordersOfUser($userId)[0]['id']));
        self::assertSame([self::MEAT], array_column($items, 'product_id'));
    }

    public function testTurkeyIsRecalculatedToPiecesByTheCalendar(): void
    {
        $this->insertColdCalendar(2041, 11, 9, 11, turkeyType: 1);
        $this->insertColdCalendar(2041, 11, 6, 8, turkeyType: 2);
        $userId = $this->insertUser('krocan');
        $this->insertRecurringOrder($userId, items: [self::TOM_TURKEY => ['other_package_size_amount' => 15, 'note' => 'velký']]);
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->trigger();

        $order = $this->ordersOfUser($userId)[0];
        self::assertSame(2583.0 + 230.0, $order['price_total']);
        $items = $this->orderItems(self::intValue($order['id']));
        self::assertCount(1, $items);
        self::assertSame([
            'product_id' => self::TOM_TURKEY,
            'product_tp_id' => 2,
            'amount' => 3.0, // 15 kg / 7 kg rounded up
            'price_per_unit' => 861,
            'price_total' => 2583,
            'weight_from' => 6.0,
            'weight_to' => 8.0,
            'note' => 'velký | Původní požadavek: 15.0 kg, pokryje: 3 ks',
        ], self::only($items[0], 'product_id', 'product_tp_id', 'amount', 'price_per_unit', 'price_total', 'weight_from', 'weight_to', 'note'));
    }

    public function testTurkeyFallsBackToTheOtherType(): void
    {
        $this->insertColdCalendar(2041, 11, 9, 11, turkeyType: 1);
        $userId = $this->insertUser('krocan');
        $this->insertRecurringOrder($userId, items: [self::TOM_TURKEY => 10.0]);
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->trigger();

        $items = $this->orderItems(self::intValue($this->ordersOfUser($userId)[0]['id']));
        self::assertSame([['product_id' => self::TURKEY, 'product_tp_id' => 1, 'amount' => 1.0]], array_map(static fn (array $item): array => self::only($item, 'product_id', 'product_tp_id', 'amount'), $items));
    }

    /**
     * SUSPECTED BUG: when nothing of the recurring order is available (turkey without weights in the calendar), an empty
     * order for 0 Kč is created and mailed.
     */
    public function testEmptyOrderIsCreatedWhenNothingIsAvailable(): void
    {
        $userId = $this->insertUser('krocan');
        $this->insertRecurringOrder($userId, items: [self::TOM_TURKEY => 10.0]);
        $this->freezeTime(self::AFTER_DEADLINE);

        $this->trigger();

        self::assertCount(2, $this->sentEmails());
        $order = $this->ordersOfUser($userId)[0];
        self::assertSame(0.0, $order['price_total']);
        self::assertSame([], $this->orderItems(self::intValue($order['id'])));
    }

    /**
     * SUSPECTED BUG: the week for the weights is ISO week + calendar year. Tuesday 2036-12-30 is ISO week 2037-W01, but the
     * calendar of week 1 of 2036 (twelve months ago) is used.
     */
    public function testTurkeyWeightsAroundNewYear(): void
    {
        $this->insertColdCalendar(2037, 1, 20, 22, turkeyType: 2);
        $this->insertColdCalendar(2036, 1, 6, 8, turkeyType: 2);
        $userId = $this->insertUser('silvestr');
        $this->insertRecurringOrder($userId, items: [self::TOM_TURKEY => 7.0]);
        $this->freezeTime('2036-12-28 12:30:00');

        $this->trigger();

        $order = $this->ordersOfUser($userId)[0];
        self::assertSame('2036-12-30', $order['date']);
        self::assertSame(['weight_from' => 6.0, 'weight_to' => 8.0], self::only($this->orderItems(self::intValue($order['id']))[0], 'weight_from', 'weight_to'));
    }

    /**
     * SUSPECTED BUG: GetProducts::all($week) remembers the products of the first call in the request, so orders for another
     * week processed in the same run get the weights (and prices) of the first one.
     */
    public function testAllOrdersOfARunUseTheWeightsOfTheFirstOne(): void
    {
        // Both closed on Thursday 2041-03-14 12:00: Friday 03-15 (week 11) and Monday 03-18 (week 12)
        $this->connection()->update('place', ['allow_order_day_5_days_before' => 1, 'allow_order_day_1_days_before' => 4], ['id' => self::PLACE_OWN_DELIVERY]);
        $this->insertColdCalendar(2041, 11, 6, 8, turkeyType: 2);
        $this->insertColdCalendar(2041, 12, 9, 11, turkeyType: 2);
        $friday = $this->insertUser('patek');
        $monday = $this->insertUser('pondeli');
        $this->insertRecurringOrder($friday, self::FRIDAY, items: [self::TOM_TURKEY => 1.0]);
        $this->insertRecurringOrder($monday, 1, '2041-03-01 00:00:00', [self::TOM_TURKEY => 1.0]);
        $this->freezeTime('2041-03-14 12:30:00');

        self::assertCount(2, $this->trigger());

        $weights = function (int $userId): array {
            $order = $this->ordersOfUser($userId)[0];

            return [$order['date'], $this->orderItems(self::intValue($order['id']))[0]['weight_from']];
        };
        self::assertSame(['2041-03-15', 6.0], $weights($friday));
        self::assertSame(['2041-03-18', 6.0], $weights($monday), 'Week 12 has 9 kg.');
    }

    /**
     * Public URL without any token.
     *
     * @return list<string>
     */
    private function trigger(): array
    {
        $this->client->request('GET', '/cron/recurring-order-trigger');
        self::assertResponseIsSuccessful();

        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($json);
        self::assertSame(['orders'], array_keys($json));
        self::assertIsArray($json['orders']);

        return array_map(self::stringValue(...), array_values($json['orders']));
    }
}
