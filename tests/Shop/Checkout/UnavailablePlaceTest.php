<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Checkout;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The admin deactivates a place or a product at any time, the carts live in the sessions for weeks.
 */
final class UnavailablePlaceTest extends ShopWebTestCase
{
    private const CHOOSE_AGAIN = 'Zvolené místo už není k dispozici, vyberte si prosím jiný způsob doručení.';
    private const ADDRESS = ['street' => 'Dlouhá 5', 'city' => 'Ostrava', 'postalCode' => self::ZIP_OWN_DELIVERY];

    /**
     * @param array<string, mixed> $session
     */
    #[DataProvider('storedPlaces')]
    public function testPlaceWhichIsNotOfferedCountsAsNone(array $session): void
    {
        $this->insertOwnDeliveryPlace();
        $this->addToCart(self::MEAT, '1');
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo();
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_SHOP]);
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_OWN_DELIVERY]);
        $this->storeInSession($session + ['pickup_place' => null, 'delivery_place' => null]);

        foreach (['/', '/nase-nabidka', '/nase-nabidka/kruty-a-krocani', '/nase-nabidka/kruty-a-krocani/vahovy-kalendar', '/nakupni-kosik', '/prihlaseni', '/registrace', '/kontakt', '/prodejni-mista', '/dekujeme-za-objednavku'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }

        $crawler = $this->client->request('GET', '/objednavka/zpusob-doruceni');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('(Zvoleno)', self::text($crawler));

        $orders = $this->fetchInt('SELECT COUNT(*) FROM "order"');
        foreach (['/objednavka/datum-objednavky', '/objednavka/kontaktni-udaje', '/objednavka/rekapitulace'] as $url) {
            $this->client->request('GET', $url);
            $this->assertRedirectsTo('/objednavka/zpusob-doruceni');
            $this->client->followRedirect();
            $this->assertFlash('warning', self::CHOOSE_AGAIN);
        }
        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/objednavka/rekapitulace');
        self::assertSame($orders, $this->fetchInt('SELECT COUNT(*) FROM "order"'));

        // The rest of the cart is kept
        $this->connection()->update('place', ['active_flag' => 1], ['id' => self::PLACE_SHOP]);
        $this->choosePickupPlace();
        $this->client->request('GET', '/objednavka/rekapitulace');
        self::assertResponseIsSuccessful();
    }

    /**
     * @return \Generator<string, array{array<string, mixed>}>
     */
    public static function storedPlaces(): \Generator
    {
        yield 'unknown' => [['pickup_place' => 999]];
        yield 'deactivated shop' => [['pickup_place' => self::PLACE_SHOP]];
        yield 'delivery as a shop' => [['pickup_place' => self::PLACE_COOL_BALIK]];
        yield 'delivery without an address' => [['delivery_place' => self::PLACE_COOL_BALIK]];
        yield 'deactivated delivery' => [['delivery_place' => self::PLACE_OWN_DELIVERY, 'delivery_address' => self::ADDRESS]];
        yield 'unknown delivery' => [['delivery_place' => 999, 'delivery_address' => self::ADDRESS]];
    }

    public function testOnlyOfferedPlacesAreAccepted(): void
    {
        $this->insertOwnDeliveryPlace();
        $wholesale = $this->insert('place', ['name' => 'Velkoobchod - výdej', 'title' => 'Velkoobchod', 'allow_only_wholesale' => 1, 'force_delivery_address' => 0, 'force_packing' => 0]);
        $inactive = $this->insert('place', ['name' => 'Zavřená prodejna', 'title' => 'Zavřená prodejna', 'active_flag' => 0, 'force_delivery_address' => 0, 'force_packing' => 0]);
        $this->choosePickupPlace();

        foreach ([999, 0, $inactive, $wholesale, self::PLACE_OWN_DELIVERY, self::PLACE_COOL_BALIK, 22] as $placeId) {
            $this->client->request('GET', '/objednavka/vybrat-misto-odberu/' . $placeId);
            $this->assertRedirectsTo('/objednavka/zpusob-doruceni');
            $crawler = $this->client->followRedirect();
            $this->assertFlash('warning', self::CHOOSE_AGAIN);
            self::assertSame('/objednavka/vybrat-misto-odberu/' . self::PLACE_SHOP, $crawler->selectLink('Vybráno')->attr('href'), 'The previous choice is kept.');
            self::assertCount(0, $crawler->filter('a[href="/objednavka/vybrat-misto-odberu/' . $placeId . '"]'));
        }

        $this->login('wholesale@example.test', 'wholesale-password');
        $crawler = $this->client->request('GET', '/objednavka/zpusob-doruceni');
        self::assertCount(1, $crawler->filter('a[href="/objednavka/vybrat-misto-odberu/' . $wholesale . '"]'));
        $this->choosePickupPlace($wholesale);
    }

    public function testDeactivatedOwnDeliveryIsReplacedByCoolBalikOrRefused(): void
    {
        $this->insertOwnDeliveryPlace();
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_OWN_DELIVERY]);
        $this->queueCoolBalikAreas([75002 => ['Tuesday']]);

        $crawler = $this->submitDeliveryAddress(self::ZIP_OWN_DELIVERY);
        self::assertStringContainsString('na tuto adresu aktuálně nerozvážíme', self::text($crawler));

        $this->submitDeliveryAddress('75002', city: 'Přerov');
        $this->assertLiveRedirect('/objednavka/datum-objednavky');
        $this->chooseDate(self::shopDay(2));
    }

    public function testProductsNotOfferedAnyMoreAreRemovedWithAMessage(): void
    {
        $more = $this->insert('product', ['name' => 'Krůtí játra', 'price' => 99, 'unit' => 'kg', 'packages_size' => '[]', 'weight_per_unit' => 1]);
        $this->addToCart($more, '1');
        $this->addToCart(self::HAM, '1');
        $this->addToCart(self::MEAT, '1');
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo();
        $this->connection()->update('product', ['active_flag' => 0], ['id' => $more]);
        $this->connection()->update('product', ['del_flag' => 1], ['id' => self::HAM]);
        $orders = $this->fetchInt('SELECT COUNT(*) FROM "order"');

        // Not what the customer saw in the recapitulation
        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/objednavka/rekapitulace');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertFlash('warning', 'Některé zboží ve vašem košíku už nenabízíme');
        self::assertSame(['Krůtí prsa: 1 kg'], $crawler->filter('.cart-items-row h3')->each(self::text(...)));
        self::assertSame($orders, $this->fetchInt('SELECT COUNT(*) FROM "order"'));

        self::assertSame(['Krůtí prsa'], array_column($this->cartLines(), 'title'));
        self::assertSame('', $this->flashes('warning'));

        $this->client->request('GET', '/objednat');
        $this->assertRedirectsTo('/dekujeme-za-objednavku');
    }

    public function testCartWithNothingLeftIsNotOrdered(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo();
        $this->connection()->update('product', ['active_flag' => 0], ['id' => self::MEAT]);
        $orders = $this->fetchInt('SELECT COUNT(*) FROM "order"');

        $this->client->request('GET', '/objednat');
        $this->client->followRedirect();
        $this->assertRedirectsTo('/nakupni-kosik');
        $this->client->followRedirect();
        $this->assertFlash('warning', 'Některé zboží ve vašem košíku už nenabízíme');
        self::assertSame($orders, $this->fetchInt('SELECT COUNT(*) FROM "order"'));
    }

    public function testChangeFromAPageWithOtherItemsIsNotApplied(): void
    {
        $this->addToCart(self::HAM, '1');
        $this->addToCart(self::MEAT, '1');
        $this->client->request('GET', '/nakupni-kosik');
        $form = $this->client->getCrawler()->filter('form[action="/prepocitat-kosik?cartItem=1"]')->form(['change_cart_item_form[quantity]' => '5']);
        $this->connection()->update('product', ['active_flag' => 0], ['id' => self::HAM]);

        foreach (['Některé zboží ve vašem košíku už nenabízíme', ''] as $message) {
            $this->client->submit($form);
            $this->assertRedirectsTo('/nakupni-kosik');
            $this->client->followRedirect();
            $this->assertFlash('warning', $message);
            self::assertSame(['1'], array_column($this->cartLines(), 'quantity'));
        }
    }

    public function testThankYouPageOfAnOrderChangedMeanwhile(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo();
        $this->client->request('GET', '/objednat');
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_SHOP]);

        $crawler = $this->client->request('GET', '/dekujeme-za-objednavku');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('dostala číslo', self::text($crawler));

        $this->connection()->update('"order"', ['del_flag' => 1], ['id' => $this->lastInsertedId('order')]);
        $crawler = $this->client->request('GET', '/dekujeme-za-objednavku');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('dostala číslo', self::text($crawler));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function storeInSession(array $values): void
    {
        $session = $this->client->getRequest()->getSession();
        foreach ($values as $name => $value) {
            $session->set($name, $value);
        }
        $session->save();
    }
}
