<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Cart;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pickup date, week of the cart and turkeys bound to the weights of a week.
 * Rychvald is open on Tuesday (order 1 day before) and Friday (2 days before).
 */
final class CartDateTest extends ShopWebTestCase
{
    public function testDateNeedsAPlace(): void
    {
        $this->client->request('GET', '/objednavka/datum-objednavky');

        $this->assertRedirectsTo('/objednavka/zpusob-doruceni');
        $this->client->followRedirect();
        $this->assertFlash('warning', 'prosím nejdříve zvolte způsob doručení');
    }

    public function testCalendarOffersOnlyOpenDays(): void
    {
        $tuesday = self::shopDay(2);
        $closed = $tuesday->modify('+7 days');
        $this->insert('place_closed_day', ['place_id' => self::PLACE_SHOP, 'date' => $closed->format('Y-m-d')]);
        $closedEverywhere = $tuesday->modify('+10 days');
        $this->insert('place_closed_day', ['place_id' => null, 'date' => $closedEverywhere->format('Y-m-d')]);

        $this->choosePickupPlace();
        $offered = $this->offeredDates();

        self::assertContains($tuesday->format('Y-m-d'), $offered);
        self::assertContains($tuesday->modify('+3 days')->format('Y-m-d'), $offered);
        self::assertNotContains($closed->format('Y-m-d'), $offered);
        self::assertNotContains($closedEverywhere->format('Y-m-d'), $offered);
        self::assertSame([], array_filter($offered, static fn (string $date): bool => !in_array((new \DateTimeImmutable($date))->format('N'), ['2', '5'], true)));
    }

    public function testChosenDateIsRememberedAndUnavailableOneRefused(): void
    {
        $tuesday = self::shopDay(2);
        $this->choosePickupPlace();
        $this->chooseDate($tuesday);
        self::assertSame($tuesday->format('d.m.Y'), $this->chosenDate());

        $this->client->request('GET', '/objednavka/vybrat-datum/' . $tuesday->modify('+1 day')->format('Y-m-d'));
        $this->assertRedirectsTo('/objednavka/datum-objednavky');
        $this->client->followRedirect();
        $this->assertFlash('warning', 'vámi vybraný den již není k dispozici');
        self::assertSame($tuesday->format('d.m.Y'), $this->chosenDate());

        // The day was closed after it had been chosen
        $this->insert('place_closed_day', ['place_id' => self::PLACE_SHOP, 'date' => $tuesday->format('Y-m-d')]);
        self::assertNull($this->chosenDate());
    }

    public function testChangingThePlaceDropsTheDateNotServedThere(): void
    {
        $this->insert('place', ['id' => 6200, 'order' => 1, 'name' => 'Úterní prodejna', 'title' => 'Úterní prodejna', 'force_delivery_address' => 0, 'force_packing' => 0, 'allow_order_day_2_days_before' => 1]);
        $tuesday = self::shopDay(2);
        $friday = self::shopDay(5);

        $this->choosePickupPlace();
        $this->chooseDate($tuesday);
        $this->choosePickupPlace(6200);
        self::assertSame($tuesday->format('d.m.Y'), $this->chosenDate());

        $this->choosePickupPlace();
        $this->chooseDate($friday);
        $this->choosePickupPlace(6200);
        self::assertNull($this->chosenDate());
    }

    /**
     * SUSPECTED BUG: only whole days are compared, the closing time (`allow_order_day_N_time`) is ignored by the shop,
     * although the admin and the recurring orders use it.
     */
    public function testDaysBeforeAreRespectedButTheClosingTimeIsIgnored(): void
    {
        $columns = [];
        foreach (range(1, 7) as $day) {
            $columns['allow_order_day_' . $day . '_days_before'] = 2;
            $columns['allow_order_day_' . $day . '_time'] = '00:00:00';
        }
        $this->connection()->update('place', $columns, ['id' => self::PLACE_SHOP]);
        $this->choosePickupPlace();

        $this->client->request('GET', '/objednavka/vybrat-datum/' . (new \DateTimeImmutable('+1 day'))->format('Y-m-d'));
        $this->assertRedirectsTo('/objednavka/datum-objednavky');

        // Closed since midnight, still accepted
        $this->chooseDate(new \DateTimeImmutable('+2 days'));
    }

    public function testDateInThePastIsRefused(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->choosePickupPlace();

        // Tuesdays, the shop is open and orders are taken one day before
        foreach (['2024-06-18', (new \DateTimeImmutable('last tuesday'))->format('Y-m-d')] as $date) {
            $this->client->request('GET', '/objednavka/vybrat-datum/' . $date);
            $this->assertRedirectsTo('/objednavka/datum-objednavky');
        }

        // A date chosen earlier that is over before the order is finished
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo();
        $session = $this->client->getRequest()->getSession();
        $session->set('date', (new \DateTimeImmutable('last tuesday'))->format('Y-m-d'));
        $session->save();
        $orders = $this->ordersCount();

        $this->finishOrder();
        $this->assertRedirectsTo('/nakupni-kosik');
        self::assertSame($orders, $this->ordersCount());
    }

    public function testTurkeyLocksTheWeekToTheSameWeights(): void
    {
        $tuesday = self::shopDay(2);
        while ($tuesday->modify('+7 days')->format('oW') !== $tuesday->modify('+7 days')->format('YW')) {
            $tuesday = $tuesday->modify('+7 days'); // the next week is around New Year, see shopDay()
        }
        $sameWeights = $tuesday->modify('+7 days');
        $otherWeights = $tuesday->modify('+14 days');
        foreach ([[$tuesday, 6, 8], [$sameWeights, 6, 8], [$otherWeights, 9, 11]] as [$date, $from, $to]) {
            $this->insertColdCalendar((int) $date->format('Y'), (int) $date->format('W'), $from, $to);
        }

        $this->addTurkey(self::TURKEY, $tuesday);
        $cart = self::text($this->client->request('GET', '/nakupni-kosik')->filter('section.content-section'));
        self::assertStringContainsString('Hmotnost: 6 až 8 kg', $cart);
        self::assertStringContainsString('Orientační cena celkem: 861 Kč', $cart); // 123 * 7

        $this->choosePickupPlace();
        $crawler = $this->client->request('GET', '/objednavka/datum-objednavky');
        self::assertStringContainsString('V košíku máte krůtu/krocana s Vámi vybranou váhou.', self::text($crawler->filter('section.choose-date')));
        $offered = $this->offeredDates();
        self::assertContains($tuesday->format('Y-m-d'), $offered);
        self::assertContains($sameWeights->format('Y-m-d'), $offered);
        self::assertNotContains($otherWeights->format('Y-m-d'), $offered);

        $this->chooseDate($sameWeights);
        $this->client->request('GET', '/objednavka/vybrat-datum/' . $otherWeights->format('Y-m-d'));
        $this->assertRedirectsTo('/objednavka/datum-objednavky');

        // Removing the turkey unlocks the week (and drops the chosen date)
        $this->addToCart(self::MEAT, '1');
        $this->post('/odebrat-z-kosiku/0');
        self::assertNull($this->chosenDate());
        $this->chooseDate($otherWeights);
    }

    public function testHalfTurkeyHasHalfTheWeight(): void
    {
        $tuesday = self::shopDay(2);
        $this->insertColdCalendar((int) $tuesday->format('Y'), (int) $tuesday->format('W'), 7, 8);

        $this->addTurkey(self::TURKEY_HALF, $tuesday);

        $cart = self::text($this->client->request('GET', '/nakupni-kosik')->filter('section.content-section'));
        self::assertStringContainsString('Hmotnost: 3.5 až 4 kg', $cart);
        self::assertStringContainsString('Orientační cena celkem: 476 Kč', $cart); // 127 * 3.75 = 476.25
    }

    public function testTurkeyDisappearsWhenItsWeekIsRemovedFromTheCalendar(): void
    {
        $tuesday = self::shopDay(2);
        $calendarId = $this->insertColdCalendar((int) $tuesday->format('Y'), (int) $tuesday->format('W'), 6, 8);
        $this->addTurkey(self::TURKEY, $tuesday);
        $this->addToCart(self::MEAT, '1');
        self::assertSame(861 + 289, $this->cartTotal());

        $this->connection()->update('calendar_cold', ['active_flag' => 0], ['id' => $calendarId]);

        self::assertSame(289, $this->cartTotal());
        self::assertSame(['Krůtí prsa'], array_column($this->cartLines(), 'title'));
    }

    /**
     * The week of the cart is ISO week number + calendar year of the chosen date (`format('W')` + `format('Y')`).
     *
     * SUSPECTED BUG: around New Year that is a different or non-existing week, so the turkeys of the right ISO week are
     * not offered. The dates are fixed in the far future: the cart has no upper limit.
     */
    #[DataProvider('newYearDates')]
    public function testWeekAroundNewYearMixesIsoWeekWithCalendarYear(string $date, int $calendarYear, int $isoYear, int $week): void
    {
        $day = new \DateTimeImmutable($date);
        self::assertSame([$calendarYear, $isoYear, $week], [(int) $day->format('Y'), (int) $day->format('o'), (int) $day->format('W')]);
        $this->openEveryDay();
        $this->choosePickupPlace();
        $this->chooseDate($day);

        $this->insertColdCalendar($isoYear, $week, 20, 22);
        self::assertStringNotContainsString('Krůta celá s droby', $this->offeredTurkeys(), 'The real ISO week is ignored.');

        $this->insertColdCalendar($calendarYear, $week, 5, 6);
        self::assertStringContainsString('Přibližně 677 Kč/ks', $this->offeredTurkeys()); // 123 * 5.5 = 676.5
    }

    /**
     * @return \Generator<string, array{string, int, int, int}>
     */
    public static function newYearDates(): \Generator
    {
        yield 'end of December in week 1 of the next year' => ['2036-12-30', 2036, 2037, 1];
        yield 'beginning of January in week 53 of the last year' => ['2038-01-01', 2038, 2037, 53];
        yield 'beginning of January in week 52 of the last year' => ['2039-01-01', 2039, 2038, 52];
    }

    public function testNormalWeekOffersItsTurkeys(): void
    {
        $day = new \DateTimeImmutable('2037-05-05');
        $this->openEveryDay();
        $this->choosePickupPlace();
        $this->chooseDate($day);

        $this->insertColdCalendar(2037, 19, 5, 6);

        self::assertStringContainsString('(19. týden 04.05. - 10.05.)', $this->offeredTurkeys());
        self::assertStringContainsString('Přibližně 677 Kč/ks', $this->offeredTurkeys());
    }

    private function openEveryDay(): void
    {
        $columns = [];
        foreach (range(1, 7) as $day) {
            $columns['allow_order_day_' . $day . '_days_before'] = 1;
        }
        $this->connection()->update('place', $columns, ['id' => self::PLACE_SHOP]);
    }

    private function offeredTurkeys(): string
    {
        $crawler = $this->client->request('GET', '/nase-nabidka/kruty-a-krocani');
        self::assertResponseIsSuccessful();

        return self::text($crawler->filter('section'));
    }

    private function addTurkey(int $productId, \DateTimeImmutable $date): void
    {
        $this->client->request('POST', '/nase-nabidka/kruty-a-krocani?productId=' . $productId, [
            'add_to_cart_form' => [
                '_token' => 'csrf-token',
                'productId' => (string) $productId,
                'quantity' => '1',
                'week' => $date->format('W'),
                'year' => $date->format('Y'),
            ],
        ]);
        $this->assertRedirectsTo('/nase-nabidka/kruty-a-krocani');
    }

    /**
     * @return list<string> Y-m-d
     */
    private function offeredDates(): array
    {
        $crawler = $this->client->request('GET', '/objednavka/datum-objednavky');
        self::assertResponseIsSuccessful();

        return array_values(array_unique($crawler->filter('td.allowed a')->each(static fn ($link): string => basename((string) $link->attr('href')))));
    }

    /**
     * Date shown as chosen, d.m.Y.
     */
    private function chosenDate(): null|string
    {
        $crawler = $this->client->request('GET', '/objednavka/datum-objednavky');
        self::assertResponseIsSuccessful();

        return preg_match('/Vybráno: \S+ - (\d{2}\.\d{2}\.\d{4})/u', self::text($crawler->filter('section.choose-date')), $matches) === 1 ? $matches[1] : null;
    }
}
