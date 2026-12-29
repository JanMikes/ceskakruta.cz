<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Cart;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CartCouponTest extends ShopWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->addToCart(self::MEAT, '1.5');
    }

    public function testCouponLowersThePrice(): void
    {
        $this->insertCoupon('SLEVA10', 10);

        $this->useCoupon('SLEVA10');
        $crawler = $this->client->followRedirect();

        $cart = self::text($crawler->filter('section.content-section'));
        self::assertStringContainsString('Sleva: -10%', $cart);
        // The unit price is discounted and rounded first: 289 * 0.9 = 260.1 → 260 * 1.5 = 390
        self::assertStringContainsString('Orientační cena celkem: 390 Kč', $cart);
        self::assertSame('SLEVA10', $crawler->filter('input[name="coupon_form[code]"]')->attr('value'));
        // The line shows 434 (433.5 rounded), the total before discount is truncated instead of rounded
        self::assertStringContainsString('Celkem: 434 Kč 390 Kč', $cart);
        self::assertStringContainsString('Před slevou: 433 Kč', $cart);
    }

    /**
     * The code is compared in SQL with an accent- and case-insensitive collation. PHP removes only lower case accents
     * (`strtolower` does not touch the multibyte capitals), so the accented capitals below match thanks to the database only.
     */
    #[DataProvider('equalCodes')]
    public function testCodeIsCaseAndAccentInsensitive(string $storedCode, string $typedCode): void
    {
        $this->insertCoupon($storedCode, 50);

        $this->useCoupon($typedCode);

        // 289 / 2 = 144.5 → 145 * 1.5 = 217.5 → 218
        self::assertSame(218, $this->cartTotal());
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function equalCodes(): \Generator
    {
        yield 'lower case typed' => ['KRUTA', 'kruta'];
        yield 'upper case typed' => ['kruta', 'KRUTA'];
        yield 'lower case accents typed' => ['KRUTA', 'krůta'];
        yield 'capital accents typed' => ['KRUTA', 'KRŮTA'];
        yield 'accents stored' => ['Krůta', 'kruta'];
        yield 'letters missing in the PHP replacement' => ['TNDO', 'ťňďó'];
        yield 'trailing space (PAD SPACE collation)' => ['KRUTA ', 'kruta'];
    }

    public function testUnknownCode(): void
    {
        $this->useCoupon('NEEXISTUJE');
        $this->client->followRedirect();

        $this->assertFlash('danger', 'takový slevový kód u nás nemůžeme najít');
        self::assertSame(434, $this->cartTotal());
    }

    public function testUnknownCodeAfterAnotherCouponIsRefused(): void
    {
        $this->insertCoupon('SLEVA10');
        $this->useCoupon('SLEVA10');

        $this->useCoupon('NEEXISTUJE');
        $this->client->followRedirect();

        $this->assertFlash('danger', 'takový slevový kód u nás nemůžeme najít');
        self::assertSame(434, $this->cartTotal());
    }

    public function testExpiredCouponAfterAnotherCouponIsRefused(): void
    {
        $this->insertCoupon('SLEVA10');
        $this->insertCoupon('STARY50', 50, ['until_date' => '2020-01-01']);
        $this->useCoupon('SLEVA10');

        $this->useCoupon('STARY50');
        $this->client->followRedirect();

        $this->assertFlash('danger', 'tento slevový kód již neplatí');
        self::assertSame(434, $this->cartTotal());
    }

    public function testCouponIsReplacedByAnotherOne(): void
    {
        $this->insertCoupon('SLEVA10');
        $this->insertCoupon('SLEVA50', 50);
        $this->useCoupon('SLEVA10');

        $this->useCoupon('SLEVA50');

        self::assertSame(218, $this->cartTotal());
    }

    public function testEmptyCodeRemovesTheCoupon(): void
    {
        $this->insertCoupon('SLEVA10');
        $this->useCoupon('SLEVA10');
        self::assertSame(390, $this->cartTotal());

        $this->useCoupon('');

        self::assertSame(434, $this->cartTotal());
        self::assertSame('', $this->flashes('danger'));
    }

    #[DataProvider('unusableFlags')]
    public function testInactiveOrDeletedCouponIsUnknown(int $active, int $deleted): void
    {
        $this->insertCoupon('SLEVA10', 10, ['active_flag' => $active, 'del_flag' => $deleted]);

        $this->useCoupon('SLEVA10');
        $this->client->followRedirect();

        $this->assertFlash('danger', 'takový slevový kód u nás nemůžeme najít');
    }

    /**
     * @return \Generator<string, array{int, int}>
     */
    public static function unusableFlags(): \Generator
    {
        yield 'inactive' => [0, 0];
        yield 'deleted' => [1, 1];
    }

    public function testCouponIsValidUntilTheEndOfItsLastDay(): void
    {
        $this->insertCoupon('DNES', 10, ['until_date' => (new \DateTimeImmutable('today'))->format('Y-m-d')]);
        $this->insertCoupon('VCERA', 10, ['until_date' => (new \DateTimeImmutable('yesterday'))->format('Y-m-d')]);

        $this->useCoupon('VCERA');
        $this->client->followRedirect();
        $this->assertFlash('danger', 'tento slevový kód již neplatí');
        self::assertSame(434, $this->cartTotal());

        $this->useCoupon('DNES');
        self::assertSame(390, $this->cartTotal());
    }

    public function testCouponLimitedByOrderDate(): void
    {
        $tuesday = self::shopDay(2);
        $this->insertCoupon('DOUTERY', 10, ['delivery_until_date' => $tuesday->format('Y-m-d')]);

        // Without a chosen date the limit is not checked
        $this->useCoupon('DOUTERY');
        self::assertSame(390, $this->cartTotal());

        // A later date is refused while the coupon is used ...
        $friday = $tuesday->modify('+3 days');
        $this->choosePickupPlace();
        $this->client->request('GET', '/objednavka/vybrat-datum/' . $friday->format('Y-m-d'));
        $this->assertRedirectsTo('/objednavka/datum-objednavky');
        $this->client->followRedirect();
        $this->assertFlash('warning', 'váš slevový kód lze použít pouze na objednávky do ' . $tuesday->format('d.m.Y'));

        // ... and the coupon is refused when the later date is chosen first
        $this->useCoupon('');
        $this->chooseDate($friday);
        $this->useCoupon('DOUTERY');
        $this->client->followRedirect();
        $this->assertFlash('warning', 'tento slevový kód lze použít pouze na objednávky do ' . $tuesday->format('d.m.Y'));
        self::assertSame(434, $this->cartTotal());
    }

    /**
     * SUSPECTED BUG: the date chosen in the calendar carries the current time of day (`createFromFormat('Y-m-d')`) and is
     * compared with midnight of the limit, so the last allowed day is refused. The other way round (date first, then the
     * coupon) the same combination is fine. (Exactly at 00:00:00 it would pass.)
     */
    public function testLastAllowedOrderDateIsRefusedInTheCalendarButNotInTheCart(): void
    {
        $tuesday = self::shopDay(2);
        $this->insertCoupon('DOUTERY', 10, ['delivery_until_date' => $tuesday->format('Y-m-d')]);
        $this->choosePickupPlace();

        $this->useCoupon('DOUTERY');
        $this->client->request('GET', '/objednavka/vybrat-datum/' . $tuesday->format('Y-m-d'));
        $this->assertRedirectsTo('/objednavka/datum-objednavky');

        $this->useCoupon('');
        $this->chooseDate($tuesday);
        $this->useCoupon('DOUTERY');
        self::assertSame(390, $this->cartTotal());
    }

    /**
     * The limit is common for all customers, orders deleted in the admin do not count.
     */
    public function testUsageLimit(): void
    {
        $couponId = $this->insertCoupon('DVAKRAT', 10, ['usage_limit' => 2]);
        $this->connection()->executeStatement('UPDATE "order" SET coupon_id = :id, del_flag = CASE WHEN id = 1 THEN 0 ELSE 1 END', ['id' => $couponId]);
        self::assertGreaterThan(2, $this->ordersCount());

        $this->useCoupon('DVAKRAT');
        self::assertSame(390, $this->cartTotal());

        $this->insertOrderWithCoupon($couponId);
        $this->useCoupon('DVAKRAT');
        $this->client->followRedirect();

        $this->assertFlash('danger', 'tento slevový kód byl již použit/vyčerpán');
        self::assertSame(434, $this->cartTotal());
    }

    /**
     * @param array<string, scalar> $change
     */
    #[DataProvider('invalidatingChanges')]
    public function testDateIsNotChosenWithACouponThatIsNotValidAnyMore(array $change): void
    {
        $couponId = $this->insertCoupon('SLEVA10');
        $this->choosePickupPlace();
        $this->useCoupon('SLEVA10');
        $this->connection()->update('coupon', $change, ['id' => $couponId]);
        $this->insertOrderWithCoupon($couponId);

        $this->client->request('GET', '/objednavka/vybrat-datum/' . self::shopDay(2)->format('Y-m-d'));

        $this->assertRedirectsTo('/nakupni-kosik');
        $crawler = $this->client->followRedirect();
        $this->assertFlash('danger', 'váš slevový kód již neplatí nebo byl vyčerpán. Odebrali jsme ho z košíku');
        self::assertNull($crawler->filter('input[name="coupon_form[code]"]')->attr('value'));

        $this->chooseDate(self::shopDay(2));
    }

    /**
     * @return \Generator<string, array{array<string, scalar>}>
     */
    public static function invalidatingChanges(): \Generator
    {
        yield 'expired' => [['until_date' => '2020-01-01']];
        yield 'used up' => [['usage_limit' => 1]];
    }

    private function insertOrderWithCoupon(int $couponId): void
    {
        $this->insert('order', [
            'place_id' => self::PLACE_SHOP, 'date' => '2026-01-09', 'email' => 'jiny@example.test', 'name' => 'Jiný', 'phone' => '+420600000000',
            'note' => '', 'price_total' => 100, 'coupon_id' => $couponId,
        ]);
    }

    public function testCouponWithoutPercentDoesNotChangeThePrice(): void
    {
        $this->insertCoupon('DAREK', null);

        $this->useCoupon('DAREK');

        self::assertSame(434, $this->cartTotal());
    }
}
