<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Database;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Characterization for the migration to PostgreSQL: TINYINT(1) flags compared with `=== 1` (a boolean column would break
 * them silently) and the position of NULL in the lists of the shop.
 */
final class ShopFlagsAndSortingTest extends ShopWebTestCase
{
    /**
     * GetProducts: `can_be_sliced_flag`, `can_be_packed_flag` (`force_packing` is covered by the cart tests).
     */
    public function testSliceAndPackOptionsFollowTheFlags(): void
    {
        foreach ([[1, 1], [1, 0], [0, 1], [0, 0], [null, 0]] as [$sliced, $packed]) {
            $this->connection()->update('product', ['can_be_sliced_flag' => $sliced, 'can_be_packed_flag' => $packed], ['id' => self::MEAT]);

            $form = $this->client->request('GET', '/nase-nabidka')->filter(sprintf('form[action="/nase-nabidka?productId=%d"]', self::MEAT));

            self::assertCount((int) $sliced, $form->filter('input[type="checkbox"][name="add_to_cart_form[slice]"]'));
            self::assertCount($packed, $form->filter('input[type="checkbox"][name="add_to_cart_form[pack]"]'));
        }
    }

    /**
     * GetPlaces: `force_delivery_address` = 1 is a delivery, 0 a shop with pickup.
     */
    public function testOnlyShopsAreOfferedForPickup(): void
    {
        $shop = $this->insert('place', ['name' => 'Nová prodejna', 'title' => 'x', 'force_delivery_address' => 0]);
        $delivery = $this->insert('place', ['name' => 'Nový rozvoz', 'title' => 'x', 'force_delivery_address' => 1]);

        $crawler = $this->client->request('GET', '/objednavka/zpusob-doruceni');
        self::assertCount(1, $crawler->filter('a[href="/objednavka/vybrat-misto-odberu/' . $shop . '"]'));
        self::assertCount(0, $crawler->filter('a[href="/objednavka/vybrat-misto-odberu/' . $delivery . '"]'));

        $page = self::text($this->client->request('GET', '/prodejni-mista')->filter('section.sales-places'));
        self::assertStringContainsString('Nová prodejna', $page);
        self::assertStringNotContainsString('Nový rozvoz', $page);
    }

    /**
     * GetAliveCalendar: `farma_doubrava`, `farma_rychvald`.
     */
    public function testFarmsOfTheAliveCalendarFollowTheFlags(): void
    {
        foreach ([[1, 0], [0, 1], [1, 1], [null, 0]] as $i => [$doubrava, $rychvald]) {
            $this->insert('calendar_dead', ['year' => 2090, 'week_number' => 10 + $i, 'farma_doubrava' => $doubrava, 'farma_rychvald' => $rychvald, 'week_age' => 6]);
        }

        $rows = $this->client->request('GET', '/krutata-k-chovu')->filter('.calendar-row')->each(self::text(...));

        $farms = array_map(static fn (string $row): array => [str_contains($row, 'Farma Doubrava'), str_contains($row, 'Farma Rychvald')], $rows);
        self::assertSame([[true, false], [false, true], [true, true], [false, false]], $farms);
        self::assertStringStartsWith('10. týden', $rows[0]);
    }

    /**
     * `ORDER BY order DESC`: NULL is last in MariaDB, first in PostgreSQL.
     */
    public function testProductsAndPlacesWithoutOrderAreLast(): void
    {
        foreach ([[null, 'Bez pořadí'], [900000, 'První'], [0, 'Předposlední']] as [$order, $name]) {
            $this->insert('product', ['order' => $order, 'name' => $name, 'type' => 1, 'unit' => 'kg', 'price' => 10]);
            $this->insert('place', ['order' => $order, 'name' => $name, 'title' => $name, 'force_delivery_address' => 0]);
        }
        $assertOrder = static function (string $page): void {
            $positions = array_map(static fn (string $name): false|int => mb_strpos($page, $name), ['První', 'Předposlední', 'Bez pořadí']);
            self::assertNotContains(false, $positions);
            $sorted = $positions;
            sort($sorted);
            self::assertSame($sorted, $positions);
        };

        $products = $this->client->request('GET', '/nase-nabidka')->filter('section');
        $assertOrder(implode(' ', $products->each(self::text(...))));
        $assertOrder(self::text($this->client->request('GET', '/prodejni-mista')->filter('section.sales-places')));
    }

    /**
     * `ORDER BY photo_id IS NULL, name`: recipes with a photo first, then by name without case, accents and Czech "ch".
     */
    public function testRecipesWithPhotoFirstThenByName(): void
    {
        $this->connection()->executeStatement('UPDATE recipe SET active_flag = 0');
        $photo = $this->insert('photo', ['filename' => 'x.jpg', 'path' => 'upload']);
        foreach ([['Žebra', null], ['Hrášek', null], ['čočka', null], ['Chilli', null], ['Cuketa', null], ['Řízek', $photo], ['Roláda', $photo]] as [$name, $photoId]) {
            $this->insert('recipe', ['name' => $name, 'photo_id' => $photoId, 'product_id' => self::MEAT]);
        }

        $names = $this->client->request('GET', '/recepty')->filter('.card-title')->each(static fn (Crawler $title): string => self::text($title));

        self::assertSame(['Řízek', 'Roláda', 'Chilli', 'čočka', 'Cuketa', 'Hrášek', 'Žebra'], $names);
    }
}
