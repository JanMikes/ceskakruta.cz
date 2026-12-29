<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop;

use CeskaKruta\Web\Tests\Shop\RecurringOrder\RecurringOrderTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Only a button of our page changes something, an opened address leads to the page with the button.
 */
final class ActionButtonsTest extends RecurringOrderTestCase
{
    private const NOT_DONE = 'Akci se nepodařilo dokončit, zkuste to prosím znovu.';

    #[DataProvider('cartActions')]
    public function testCartChangesOnlyByItsButtons(string $url, string $page): void
    {
        $this->prepareOrder();
        $orders = $this->ordersCount();

        $this->client->request('GET', $url);
        $this->assertRedirectsTo($page);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('', $this->flashes('danger'));

        foreach ($this->refusedRequests() as [$fields, $server]) {
            $this->client->request('POST', $url, $fields, server: $server);
            $this->assertRedirectsTo($page);
            $this->client->followRedirect();
            $this->assertFlash('danger', self::NOT_DONE);
        }

        self::assertCount(1, $this->cartLines());
        self::assertSame($orders, $this->ordersCount());
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function cartActions(): \Generator
    {
        yield 'finish the order' => ['/objednat', '/objednavka/rekapitulace'];
        yield 'remove an item' => ['/odebrat-z-kosiku/0', '/nakupni-kosik'];
        yield 'empty the cart' => ['/vyprazdnit-kosik', '/nakupni-kosik'];
    }

    public function testAccountChangesOnlyByItsButtons(): void
    {
        $userId = $this->insertUser('tlacitka');
        $this->insertRecurringOrder($userId);
        $this->login('tlacitka@recurring.test', self::PASSWORD);
        $page = '/uzivatel/pravidelne-objednavky?day=2';
        $tables = fn (): array => array_map(fn (string $table): int => $this->fetchInt('SELECT COUNT(*) FROM ' . $table), ['recurring_order', 'recurring_order_item', 'recurring_order_skip']);
        $before = $tables();

        foreach ([
            '/uzivatel/zrusit-pravidelnou-objednavku/2' => $page,
            '/uzivatel/preskocit-pravidelnou-objednavku/2' => $page,
            '/uzivatel/zrusit-preskoceni-pravidelne-objednavky/2' => $page,
            '/uzivatel/kopirovat-pravidelnou-objednavku' => '/uzivatel/pravidelne-objednavky',
            '/uzivatel/objednavky/1/zopakovat' => '/uzivatel/objednavky',
            $page => $page,
        ] as $url => $redirect) {
            if ($url !== $page) {
                $this->client->request('GET', $url);
                $this->assertRedirectsTo($redirect);
            }
            foreach ($this->refusedRequests() as [$fields, $server]) {
                $this->client->request('POST', $url, $fields + ['source_day' => '2', 'target_day' => '3', 'item' => [self::MEAT => ['amount' => ['' => '9'], 'note' => '']]], server: $server);
                $this->assertRedirectsTo($redirect);
                $this->client->followRedirect();
                $this->assertFlash('danger', self::NOT_DONE);
            }
            self::assertSame($before, $tables(), $url);
        }

        $this->client->request('POST', '/logout', ['_csrf_token' => 'csrf-token'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseStatusCodeSame(403);
        $this->assertLoggedInAs('tlacitka@recurring.test');
    }

    public function testRecurringOrderButtonsAboveAndBelowTheForm(): void
    {
        $userId = $this->insertUser('tlacitka');
        $this->insertRecurringOrder($userId);
        $this->login('tlacitka@recurring.test', self::PASSWORD);

        foreach ([0, 1] as $position) {
            foreach ([
                'Přeskočit příští objednávku' => 'Příští pravidelná objednávka na tento den byla přeskočena.',
                'Zrušit přeskočení' => 'zrušeno',
                'Středa' => 'Pravidelná objednávka byla úspěšně zkopírována.',
            ] as $button => $message) {
                $crawler = $this->client->request('GET', '/uzivatel/pravidelne-objednavky?day=2');
                $buttons = $crawler->filter('button[form="recurring-order-action"]')->reduce(static fn ($node): bool => self::text($node) === $button);
                self::assertCount(2, $buttons, $button);
                $this->client->submit($buttons->eq($position)->form());
                $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
                $this->client->followRedirect();
                self::assertStringContainsString($message, $this->flashes('success'));
            }
        }

        $crawler = $this->client->request('GET', '/uzivatel/pravidelne-objednavky?day=2');
        $this->client->submit($crawler->selectButton('Zrušit pravidelné objednávání na: Úterý')->form());
        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        self::assertSame([3], array_map(self::intValue(...), $this->connection()->fetchFirstColumn('SELECT day_of_week FROM recurring_order WHERE user_id = :id', ['id' => $userId])));
    }

    public function testButtonsOfTheOrder(): void
    {
        $this->addToCart(self::HAM, '1');
        $this->addToCart(self::MEAT, '1');

        $crawler = $this->client->request('GET', '/nakupni-kosik');
        $this->client->submit($crawler->filter('button[formaction="/odebrat-z-kosiku/0"]')->form());
        $this->assertRedirectsTo('/nakupni-kosik');
        self::assertSame(['Krůtí prsa'], array_column($this->cartLines(), 'title'));

        $this->prepareOrder();
        $orders = $this->ordersCount();
        $this->client->request('GET', '/objednat');
        $crawler = $this->client->followRedirect();
        $this->assertFlash('warning', 'Objednávka ještě není odeslaná');
        $form = $crawler->selectButton('Závazně objednat')->form();

        // The second click gets the page of the order created by the first one
        foreach ([1, 2] as $_) {
            $this->client->submit($form);
            $this->assertRedirectsTo('/dekujeme-za-objednavku');
        }
        self::assertSame($orders + 1, $this->ordersCount());
    }

    private function prepareOrder(): void
    {
        $this->addToCart(self::MEAT, '1');
        $this->choosePickupPlace();
        $this->chooseDate(self::shopDay(2));
        $this->submitContactInfo();
        $this->assertLiveRedirect('/objednavka/rekapitulace');
    }

    /**
     * @return list<array{array<string, string>, array<string, string>}> fields and headers
     */
    private function refusedRequests(): array
    {
        return [
            [[], []],
            [['_token' => 'x'], []],
            [['_token' => 'csrf-token'], ['HTTP_SEC_FETCH_SITE' => 'cross-site']],
            [['_token' => 'csrf-token'], ['HTTP_SEC_FETCH_SITE' => 'same-site']],
        ];
    }
}
