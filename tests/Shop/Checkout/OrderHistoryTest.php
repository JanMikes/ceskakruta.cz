<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Checkout;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "My orders": list, detail and repeating an order. Integer flags of GetOrders are compared with `=== 1`.
 */
final class OrderHistoryTest extends ShopWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->connection()->update('"order"', ['user_id' => null], ['user_id' => self::CUSTOMER_ID]);
        $this->login();
    }

    public function testListsOwnOrdersNewestFirst(): void
    {
        $first = $this->insertOrder(['price_total' => 433.5]);
        $second = $this->insertOrder(['ins_dt' => '2026-01-01 08:00:00', 'coupon_id' => $this->insertCoupon('SLEVA10', 10)]);
        $this->insertOrder(['user_id' => 3]);
        $this->insertOrder(['active_flag' => 0]);
        $this->insertOrder(['del_flag' => 1]);

        $crawler = $this->client->request('GET', '/uzivatel/objednavky');

        self::assertResponseIsSuccessful();
        self::assertSame([
            sprintf('Číslo: %d 01.01.2026 08:00 Objednáno na: 09.01.2026 Sleva -10%% Cena: 100 Kč Detail Zopakovat objednávku', $second),
            sprintf('Číslo: %d 05.01.2026 07:30 Objednáno na: 09.01.2026 Cena: 433.5 Kč Detail Zopakovat objednávku', $first),
        ], $crawler->filter('section .shadow.my-3')->each(self::text(...)));
    }

    public function testDetailShowsCardPaymentAndPacking(): void
    {
        foreach ([[1, 1, true], [0, 0, false], [null, null, false]] as [$payByCard, $isPacked, $shown]) {
            $orderId = $this->insertOrder(['pay_by_card' => $payByCard]);
            $this->insertItem($orderId, ['is_packed' => $isPacked]);

            $page = self::text($this->client->request('GET', '/uzivatel/objednavky/' . $orderId)->filter('section.content-section'));

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Krůtí prsa Poznámka: tenké 1.5 kg 289 Kč/kg 434 Kč', $page);
            self::assertSame($shown, str_contains($page, 'Platba kartou'));
            self::assertSame($shown, str_contains($page, '+15 Kč balení'));
        }
    }

    public function testRepeatsPickupOrder(): void
    {
        $orderId = $this->insertOrder([]);
        $this->insertItem($orderId, ['is_sliced' => 1, 'is_packed' => 1]);
        $this->insertItem($orderId, ['is_sliced' => 0, 'is_packed' => null, 'note' => null]);
        $this->insertItem($orderId, ['product_id' => 102]); // not sold any more
        $this->insertItem($orderId, ['product_id' => self::HAM, 'amount' => 0]); // from the time when the cart accepted it
        $this->insertItem($orderId, ['product_id' => self::HAM, 'amount' => -1]);
        $this->addToCart(self::HAM, '1');

        $this->client->request('POST', '/uzivatel/objednavky/' . $orderId . '/zopakovat');

        $this->assertRedirectsTo('/nakupni-kosik');
        $this->client->followRedirect();
        $this->assertFlash('success', 'Objednávka byla úspěšně zkopírována do košíku.');
        $this->assertFlash('warning', 'Některé zboží ve vašem košíku už nenabízíme');
        // The previous cart is replaced
        self::assertSame([
            ['title' => 'Krůtí prsa', 'quantity' => '1.5', 'note' => 'tenké', 'slice' => true, 'pack' => true],
            ['title' => 'Krůtí prsa', 'quantity' => '1.5', 'note' => '', 'slice' => false, 'pack' => false],
        ], $this->cartLines());
        $this->chooseDate(self::shopDay(2));
    }

    public function testRepeatsDeliveryOrder(): void
    {
        $this->insertOwnDeliveryPlace();
        $orderId = $this->insertOrder(['delivery_street' => 'Dlouhá 5', 'delivery_city' => 'Ostrava', 'delivery_postal_code' => '700 30']);
        $this->insertItem($orderId, []);

        $this->client->request('POST', '/uzivatel/objednavky/' . $orderId . '/zopakovat');

        self::assertSame(434 + 35 + 195, $this->cartTotal());
    }

    /**
     * Places and products are only deactivated, old orders keep them.
     */
    public function testDetailShowsPlaceAndProductsNotOfferedAnyMore(): void
    {
        $orderId = $this->insertOrder([]);
        $this->insertItem($orderId, []);
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_SHOP]);
        $this->connection()->update('product', ['active_flag' => 0], ['id' => self::MEAT]);

        $page = self::text($this->client->request('GET', '/uzivatel/objednavky/' . $orderId)->filter('section.content-section'));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Doprava: Rychvald - Prodejna', $page);
        self::assertStringContainsString('Krůtí prsa Poznámka: tenké 1.5 kg 289 Kč/kg 434 Kč', $page);

        $this->connection()->update('"order"', ['place_id' => null], ['id' => $orderId]);
        foreach (['/uzivatel/objednavky', '/uzivatel/objednavky/' . $orderId] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
        }
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    #[DataProvider('ordersWithoutDelivery')]
    public function testRepeatsTheItemsWhenTheDeliveryIsNotPossibleAnyMore(array $columns): void
    {
        $this->insertOwnDeliveryPlace();
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_OWN_DELIVERY]);
        $this->queueCoolBalikAreas();
        $orderId = $this->insertOrder($columns);
        $this->insertItem($orderId, []);

        $this->client->request('POST', '/uzivatel/objednavky/' . $orderId . '/zopakovat');

        $this->assertRedirectsTo('/nakupni-kosik');
        $this->client->followRedirect();
        $this->assertFlash('success', 'Objednávka byla úspěšně zkopírována do košíku.');
        $this->assertFlash('warning', 'Způsob doručení z této objednávky teď nemůžeme použít, vyberte si prosím nový.');
        self::assertSame(['Krůtí prsa'], array_column($this->cartLines(), 'title'));
        self::assertSame(434, $this->cartTotal());
    }

    /**
     * @return \Generator<string, array{array<string, scalar|null>}>
     */
    public static function ordersWithoutDelivery(): \Generator
    {
        yield 'deactivated shop' => [['place_id' => self::PLACE_OWN_DELIVERY]];
        yield 'no place' => [['place_id' => null]];
        yield 'deactivated delivery' => [['place_id' => self::PLACE_OWN_DELIVERY, 'delivery_street' => 'Dlouhá 5', 'delivery_city' => 'Ostrava', 'delivery_postal_code' => '70030']];
    }

    public function testForeignOrderKeepsTheCart(): void
    {
        $orderId = $this->insertOrder(['user_id' => 3]);
        $this->insertItem($orderId, []);
        $this->addToCart(self::HAM, '1');

        $this->client->request('GET', '/uzivatel/objednavky/' . $orderId);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/uzivatel/objednavky/' . $orderId . '/zopakovat');
        $this->assertRedirectsTo('/nakupni-kosik');
        $this->client->followRedirect();
        $this->assertFlash('danger', 'Při kopírování objednávky došlo k chybě.');
        self::assertSame(['Krůtí šunka'], array_column($this->cartLines(), 'title'));
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    private function insertOrder(array $columns): int
    {
        return $this->insert('order', $columns + [
            'user_id' => self::CUSTOMER_ID,
            'place_id' => self::PLACE_SHOP,
            'date' => '2026-01-09',
            'email' => self::CUSTOMER_EMAIL,
            'name' => 'Zákazník',
            'phone' => '+420222222222',
            'note' => '',
            'price_total' => 100,
            'ins_dt' => '2026-01-05 07:30:00',
        ]);
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    private function insertItem(int $orderId, array $columns): void
    {
        $this->insert('order_item', $columns + [
            'order_id' => $orderId,
            'product_id' => self::MEAT,
            'amount' => 1.5,
            'price_per_unit' => 289,
            'price_packing' => 15,
            'price_total' => 434,
            'note' => 'tenké',
        ]);
    }
}
