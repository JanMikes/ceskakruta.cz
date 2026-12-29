<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Support;

use CeskaKruta\Web\Services\CoolBalikDelivery;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Base for the characterization tests of the customer-facing shop (cart, checkout, account, recurring orders, newsletter).
 * They describe today's behaviour incl. its bugs (marked `SUSPECTED BUG`) as the safety net for the platform migration.
 *
 * Time: `freezeTime()` only affects code using ClockInterface (recurring orders, ordering deadline). The cart, coupons
 * and calendars call `new DateTimeImmutable()` directly, so their tests derive dates from the real today (`shopDay()`),
 * or use a fixed far-future date (the cart has no upper limit).
 */
abstract class ShopWebTestCase extends WebTestCase
{
    use ClockSensitiveTrait;
    use DatabaseHelpers;

    // Fixture rows (tests/database/fixtures.sql)
    protected const CUSTOMER_ID = 2;
    protected const CUSTOMER_EMAIL = 'customer@example.test';
    protected const CUSTOMER_PASSWORD = 'customer-password';
    protected const MEAT = 100; // Krůtí prsa, 289 Kč/kg, packing 15 Kč
    protected const HAM = 101; // Krůtí šunka, 89 Kč/ks, can not be packed
    protected const TURKEY = 1; // Krůta celá, 123 Kč/kg
    protected const TURKEY_HALF = 2; // Půlka krůty, 127 Kč/kg
    protected const PLACE_SHOP = 1; // Rychvald, open Tue (1 day before) and Fri (2 days before)
    protected const PLACE_COOL_BALIK = 21; // Tue and Fri, 3 days before, forced packing

    // Own delivery, hardcoded id in CeskaKrutaDelivery; not in the fixtures, see insertOwnDeliveryPlace()
    protected const PLACE_OWN_DELIVERY = 20;
    protected const ZIP_OWN_DELIVERY = '70030'; // Mon-Fri
    protected const ZIP_COOL_BALIK = '60200'; // Not served by the own delivery

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        HttpMock::reset();
        $this->client = self::createBrowser();
        self::forgetCoolBalikAreas();
    }

    /**
     * With the header that every current browser sends.
     */
    protected static function createBrowser(): KernelBrowser
    {
        return self::createClient(server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    protected function tearDown(): void
    {
        self::forgetCoolBalikAreas();
        HttpMock::reset();

        parent::tearDown();
    }

    /**
     * Freezes ClockInterface (Prague time) for all following requests, the clock is global so it survives kernel reboots.
     */
    protected function freezeTime(string $pragueTime): void
    {
        self::mockTime(new \DateTimeImmutable($pragueTime, new \DateTimeZone('Europe/Prague')));
    }

    /**
     * Logs in through the real login form.
     */
    protected function login(string $email = self::CUSTOMER_EMAIL, string $password = self::CUSTOMER_PASSWORD): void
    {
        $crawler = $this->client->request('GET', '/prihlaseni');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[action="/prihlaseni"]')->form(), [
            '_username' => $email,
            '_password' => $password,
        ]);
    }

    /**
     * What a button of a page sends.
     *
     * @param array<string, mixed> $fields
     */
    protected function post(string $url, array $fields = []): Crawler
    {
        return $this->client->request('POST', $url, $fields + ['_token' => 'csrf-token']);
    }

    protected function logout(): void
    {
        $this->post('/logout', ['_csrf_token' => 'csrf-token']);
        $this->assertRedirectsTo('/');
    }

    protected function finishOrder(): void
    {
        $this->post('/objednat');
    }

    protected function assertLoggedInAs(string $email): void
    {
        $crawler = $this->client->request('GET', '/uzivatel/muj-ucet');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($email, $crawler->filter('section table')->text());
    }

    protected function assertNotLoggedIn(): void
    {
        $this->client->request('GET', '/uzivatel/muj-ucet');
        $this->assertRedirectsTo('/prihlaseni');
    }

    protected function sessionId(): string
    {
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie, 'No session.');

        return $cookie->getValue();
    }

    protected function assertRedirectsTo(string $path): void
    {
        self::assertResponseRedirects();
        self::assertSame($path, $this->location());
    }

    /**
     * Location header without scheme and host.
     */
    protected function location(): string
    {
        return (string) preg_replace('~^https?://[^/]+~', '', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * Any flash of the type on the current page (older ones not displayed yet may be there too).
     */
    protected function assertFlash(string $type, string $message): void
    {
        self::assertStringContainsString($message, $this->flashes($type));
    }

    protected function flashes(string $type): string
    {
        return implode(' | ', $this->client->getCrawler()->filter('.flashes .alert-' . $type)->each(self::text(...)));
    }

    /**
     * Text of the node with (non-breaking) whitespace collapsed to single spaces.
     */
    protected static function text(Crawler $node): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $node->text()));
    }

    /**
     * Posts the "add to cart" form of /nase-nabidka.
     *
     * @param array<string, string> $fields
     */
    protected function addToCart(int $productId, string $quantity = '1', array $fields = []): void
    {
        $this->client->request('POST', '/nase-nabidka?productId=' . $productId, [
            'add_to_cart_form' => ['productId' => (string) $productId, 'quantity' => $quantity] + $fields + ['_token' => 'csrf-token'],
        ]);
        $this->assertRedirectsTo('/nase-nabidka');
    }

    /**
     * Lines of the cart page.
     *
     * @return list<array{title: string, quantity: string, note: string, slice: bool, pack: bool}>
     */
    protected function cartLines(): array
    {
        $crawler = $this->client->request('GET', '/nakupni-kosik');
        self::assertResponseIsSuccessful();

        return $crawler->filter('form[action^="/prepocitat-kosik"]')->each(static fn (Crawler $form): array => [
            'title' => self::text($form->filter('h3')),
            'quantity' => (string) $form->filter('input[name="change_cart_item_form[quantity]"]')->attr('value'),
            'note' => (string) $form->filter('input[name="change_cart_item_form[note]"]')->attr('value'),
            'slice' => $form->filter('input[type="checkbox"][name="change_cart_item_form[slice]"][checked]')->count() > 0,
            // Forced packing is rendered as a disabled checkbox without a name
            'pack' => $form->filter('input[type="checkbox"][name="change_cart_item_form[pack]"][checked], input[type="checkbox"][disabled][checked]')->count() > 0,
        ]);
    }

    /**
     * "Orientační cena celkem" of the cart page.
     */
    protected function cartTotal(): int
    {
        $crawler = $this->client->request('GET', '/nakupni-kosik');
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match('/Orientační cena celkem: (-?[\d ]+) Kč/u', self::text($crawler->filter('section.content-section')), $matches));

        return (int) str_replace(' ', '', $matches[1]);
    }

    protected function useCoupon(string $code): void
    {
        $crawler = $this->client->request('GET', '/nakupni-kosik');
        $this->client->submit($crawler->filter('form[name="coupon_form"]')->form(), ['coupon_form[code]' => $code]);
        $this->assertRedirectsTo('/nakupni-kosik');
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    protected function insertCoupon(string $code, null|int $percent = 10, array $columns = []): int
    {
        return $this->insert('coupon', ['code' => $code, 'percent_value' => $percent] + $columns);
    }

    protected function insertOwnDeliveryPlace(int $daysBefore = 1, null|string $time = null): void
    {
        $place = [
            'id' => self::PLACE_OWN_DELIVERY,
            'is_cool_balik' => 0,
            'order' => 35,
            'name' => 'Rozvoz Česká Krůta',
            'title' => 'Rozvoz Česká Krůta',
            'force_delivery_address' => 1,
            'force_packing' => 0,
        ];
        foreach (range(1, 5) as $day) {
            $place['allow_order_day_' . $day . '_days_before'] = $daysBefore;
            $place['allow_order_day_' . $day . '_time'] = $time;
        }

        $this->insert('place', $place);
    }

    protected function insertColdCalendar(int $year, int $week, float $weightFrom, float $weightTo, int $turkeyType = 1): int
    {
        return $this->insert('calendar_cold', [
            'product_tp_id' => $turkeyType,
            'year' => $year,
            'week_number' => $week,
            'weight_from' => $weightFrom,
            'weight_to' => $weightTo,
        ]);
    }

    /**
     * First given ISO weekday (1 = Monday) at least `$minDays` ahead, not in a week around New Year where the ISO year
     * and the calendar year differ (the code mixes them, that is pinned separately with fixed dates).
     */
    protected static function shopDay(int $isoWeekday, int $minDays = 14): \DateTimeImmutable
    {
        $date = new \DateTimeImmutable(sprintf('today +%d days', $minDays));

        while ((int) $date->format('N') !== $isoWeekday || $date->format('o') !== $date->format('Y')) {
            $date = $date->modify('+1 day');
        }

        return $date;
    }

    protected function choosePickupPlace(int $placeId = self::PLACE_SHOP): void
    {
        $this->client->request('GET', '/objednavka/vybrat-misto-odberu/' . $placeId);
        $this->assertRedirectsTo('/objednavka/datum-objednavky');
    }

    protected function chooseDate(\DateTimeImmutable $date): void
    {
        $this->client->request('GET', '/objednavka/vybrat-datum/' . $date->format('Y-m-d'));
        $this->assertRedirectsTo('/objednavka/kontaktni-udaje');
    }

    /**
     * Submits the delivery address live form.
     */
    protected function submitDeliveryAddress(string $postalCode, string $street = 'Dlouhá 5', string $city = 'Ostrava'): Crawler
    {
        return $this->submitLiveForm('/objednavka/zpusob-doruceni', 'delivery_form', [
            'street' => $street,
            'city' => $city,
            'postalCode' => $postalCode,
        ]);
    }

    /**
     * Submits the contact info live form.
     *
     * @param array<string, scalar|null> $values
     */
    protected function submitContactInfo(array $values = []): Crawler
    {
        return $this->submitLiveForm('/objednavka/kontaktni-udaje', 'order_form', $values + [
            'name' => 'Jana Nováková',
            'email' => 'jana@example.test',
            'phone' => '+420777123456',
            'note' => 'Zvonit dvakrát',
            'payByCard' => '',
            'termsAgreement' => '1',
        ]);
    }

    /**
     * Does what the browser does with a form in a live component: takes the props from the page and posts the changed
     * fields to the `handleSubmit` action. (The UX test helper mounts the component outside of a request = no session cart.)
     *
     * @param array<string, scalar|null> $values
     */
    private function submitLiveForm(string $page, string $formName, array $values): Crawler
    {
        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();

        $component = $crawler->filter('[data-live-props-value]')->reduce(
            static fn (Crawler $node): bool => $node->filter(sprintf('form[name="%s"]', $formName))->count() > 0,
        );
        self::assertCount(1, $component, sprintf('Live component with form "%s" not found on %s.', $formName, $page));

        $updated = [];
        foreach ($values as $field => $value) {
            $updated[$formName . '.' . $field] = $value;
        }

        $server = ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $csrfToken = $component->attr('data-live-csrf-value');
        if ($csrfToken !== null) {
            $server['HTTP_X_CSRF_TOKEN'] = $csrfToken;
        }

        return $this->client->request('POST', $component->attr('data-live-url-value') . '/handleSubmit', [
            'data' => json_encode([
                'props' => json_decode((string) $component->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR),
                'updated' => $updated,
                'validatedFields' => array_keys($updated),
            ], JSON_THROW_ON_ERROR),
        ], server: $server);
    }

    /**
     * Live components redirect with 204 + Location header (the browser part does the visit).
     */
    protected function assertLiveRedirect(string $path): void
    {
        self::assertTrue($this->client->getResponse()->headers->has('Location'), 'No redirect: ' . substr((string) $this->client->getResponse()->getContent(), 0, 2000));
        self::assertSame($path, $this->location());
    }

    /**
     * Queues the Boxxi `GET /areas` response: postal codes and English names of the delivery days.
     *
     * @param array<int, list<string>> $daysByPostalCode
     */
    protected function queueCoolBalikAreas(array $daysByPostalCode = [60200 => ['Tuesday', 'Friday']]): void
    {
        $areas = [];
        foreach ($daysByPostalCode as $postalCode => $days) {
            $areas[] = ['Days' => $days, 'CodesArray' => [$postalCode]];
        }

        HttpMock::queue(new MockResponse(json_encode($areas, JSON_THROW_ON_ERROR)));
    }

    /**
     * The areas are kept in a private static property and for one day in the app cache, both would leak between tests.
     */
    protected static function forgetCoolBalikAreas(): void
    {
        (new \ReflectionProperty(CoolBalikDelivery::class, 'mapping'))->setValue(null, null);
        self::getContainer()->get(CacheInterface::class)->delete('coolbalik_postal_codes');
    }

    /**
     * Mails sent by the last request, in the order of sending.
     *
     * @return list<Email>
     */
    protected function sentEmails(): array
    {
        return $this->emails(queued: false);
    }

    /**
     * Mailer transports (X-Transport) chosen for the mails of the last request, null = the default one.
     * The header is removed on sending, so it is read from the "queued" event.
     *
     * @return list<null|string>
     */
    protected function chosenTransports(): array
    {
        return array_map(
            static fn (Email $email): null|string => $email->getHeaders()->get('X-Transport')?->getBodyAsString(),
            $this->emails(queued: true),
        );
    }

    /**
     * @return list<Email>
     */
    private function emails(bool $queued): array
    {
        $emails = [];
        foreach (self::getMailerEvents() as $event) {
            if ($event->isQueued() === $queued) {
                $message = $event->getMessage();
                self::assertInstanceOf(Email::class, $message);
                $emails[] = $message;
            }
        }

        return $emails;
    }

    protected static function recipient(Email $email): string
    {
        return implode(', ', array_map(static fn ($address): string => $address->getAddress(), $email->getTo()));
    }

    /**
     * Visible text of the HTML mail.
     */
    protected static function mailText(Email $email): string
    {
        $html = $email->getHtmlBody();
        self::assertIsString($html);

        return self::text((new Crawler($html))->filter('body'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function lastOrder(): array
    {
        return $this->fetchRow('order', $this->lastInsertedId('order'));
    }

    protected function ordersCount(): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM "order"');
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function orderItems(int $orderId): array
    {
        return $this->connection()->fetchAllAssociative('SELECT * FROM order_item WHERE order_id = :id ORDER BY id', ['id' => $orderId]);
    }

    /**
     * Subset of a row.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    protected static function only(array $row, string ...$columns): array
    {
        return array_intersect_key($row, array_flip($columns));
    }

    protected static function intValue(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    protected static function stringValue(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
