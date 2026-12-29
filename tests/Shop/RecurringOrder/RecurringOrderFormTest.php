<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\RecurringOrder;

use CeskaKruta\Web\Exceptions\RecurringOrderDayWithoutDelivery;
use CeskaKruta\Web\Message\SaveRecurringOrder;
use CeskaKruta\Web\Message\SaveRecurringOrderExtras;
use CeskaKruta\Web\Tests\Support\HttpMock;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * /uzivatel/pravidelne-objednavky: the customer edits, copies, skips and cancels the recurring order of a weekday.
 */
final class RecurringOrderFormTest extends RecurringOrderTestCase
{
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userId = $this->insertUser('zakaznik');
        $this->freezeTime('2041-03-08 10:00:00'); // Friday
        $this->login('zakaznik@recurring.test', self::PASSWORD);
    }

    public function testRequiresLogin(): void
    {
        $this->logout();

        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');

        $this->assertRedirectsTo('/prihlaseni');
    }

    public function testShowsDeadlineAndProducts(): void
    {
        $this->insert('user_banned_product', ['user_id' => $this->userId, 'product_id' => self::HAM]);

        $crawler = $this->openDay();

        $page = self::text($crawler->filter('section.content-section'));
        self::assertStringContainsString('Na tento den nemáte žádnou pravidelnou objednávku', $page);
        self::assertStringContainsString('(doručení 12.03.)', $page);
        self::assertStringContainsString('(10.03.2041 12:00)', $page);
        // Tom turkeys are always offered (no halves and no type 1), a banned product is not
        self::assertSame(['3001', '47', '49', '100'], $this->offeredProducts($crawler, 'item'));
        // Turkeys without weights in the calendar are not offered as one-time items
        self::assertSame(['3001', '100'], $this->offeredProducts($crawler, 'extra_item'));
    }

    public function testCreatesOrder(): void
    {
        $form = $this->dayForm();
        $form['item[100][amount][500]'] = '3';
        $form['item[100][amount][other]'] = '0.25';
        $form['item[100][note]'] = 'Na řízky';
        $this->untick($form, 'item[100][is_packed]');
        $form['item[101][amount][other]'] = '4';
        $this->client->submit($form);

        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        $crawler = $this->client->followRedirect();
        $this->assertFlash('success', 'Uložili jsme vaši pravidelnou objednávku.');
        self::assertStringContainsString('Zrušit pravidelné objednávání na: Úterý', self::text($crawler->filter('section.content-section')));

        $orders = $this->connection()->fetchAllAssociative('SELECT * FROM recurring_order WHERE user_id = :id', ['id' => $this->userId]);
        self::assertCount(1, $orders);
        self::assertSame(['last_ordered_at' => null, 'day_of_week' => self::TUESDAY], self::only($orders[0], 'last_ordered_at', 'day_of_week'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/', self::stringValue($orders[0]['id']));
        self::assertSame([
            // JSON in a text column
            ['product_id' => 100, 'packages' => '[{"sizeG":500.0,"amount":3}]', 'other_package_size_amount' => 0.25, 'note' => 'Na řízky', 'is_sliced' => true, 'is_packed' => false],
            ['product_id' => 101, 'packages' => '[]', 'other_package_size_amount' => 4.0, 'note' => '', 'is_sliced' => true, 'is_packed' => false],
        ], $this->items());
    }

    /**
     * `recurring_order_item.note` is NOT NULL: MariaDB saved '' for a missing note, PostgreSQL refuses NULL.
     */
    public function testRequestWithoutNotes(): void
    {
        $this->insertRecurringOrder($this->userId, items: [self::MEAT => ['packages' => '[]', 'other_package_size_amount' => 1.0, 'note' => 'stará']]);
        $form = $this->dayForm();
        $values = $form->getPhpValues();
        self::assertIsArray($values['item']);
        $values['item'] = [
            self::MEAT => ['amount' => ['other' => '2']],
            self::HAM => ['amount' => ['other' => '3']],
        ];
        $values['extra_item'] = [self::HAM => ['amount' => ['other' => '4']]];

        $this->client->request($form->getMethod(), $form->getUri(), $values);

        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        self::assertSame([[self::MEAT, 2.0, ''], [self::HAM, 3.0, '']], array_map(
            static fn (array $item): array => [$item['product_id'], $item['other_package_size_amount'], $item['note']],
            $this->items(),
        ));
        self::assertSame([null], array_column($this->items('recurring_order_extra_item'), 'note'));
    }

    /**
     * The textarea has a maxlength, a longer text can come only from a request made by hand. MariaDB cut it as well.
     */
    public function testTooLongNotesAreCutToTheColumn(): void
    {
        $form = $this->dayForm();
        $form['item[100][amount][other]'] = '1';
        $form['item[100][note]'] = str_repeat('ž', 300);
        $form['extra_item[101][amount][other]'] = '1';
        $form['extra_item[101][note]'] = str_repeat('ž', 300);
        $this->client->submit($form);

        self::assertSame([str_repeat('ž', 255)], array_column($this->items(), 'note'));
        self::assertSame([str_repeat('ž', 255)], array_column($this->items('recurring_order_extra_item'), 'note'));
    }

    public function testEditsExistingOrder(): void
    {
        $id = $this->insertRecurringOrder($this->userId, items: [self::MEAT => ['packages' => '[{"sizeG":500,"amount":2}]', 'note' => 'stará'], self::HAM => 1.0]);

        $form = $this->dayForm();
        self::assertSame('2', $this->fieldValue($form, 'item[100][amount][500]'));
        self::assertSame('stará', $this->fieldValue($form, 'item[100][note]'));
        $form['item[100][amount][500]'] = '0';
        $form['item[100][amount][1000]'] = '1';
        $form['item[100][note]'] = 'nová';
        $form['item[101][amount][other]'] = '0';
        $form['item[3001][amount][other]'] = '2';
        $this->client->submit($form);

        self::assertSame([
            ['product_id' => 100, 'packages' => '[{"sizeG":1000.0,"amount":1}]', 'other_package_size_amount' => 0.0, 'note' => 'nová', 'is_sliced' => false, 'is_packed' => false],
            ['product_id' => 3001, 'packages' => '[]', 'other_package_size_amount' => 2.0, 'note' => '', 'is_sliced' => true, 'is_packed' => true],
        ], $this->items());
        self::assertSame($this->userId, $this->recurringOrder($id)['user_id'], 'The same order is kept.');
    }

    #[DataProvider('validAmounts')]
    public function testAmountAcceptsDecimalPointAndComma(string $typed, float $saved): void
    {
        $form = $this->dayForm();
        $form['item[100][amount][other]'] = $typed;
        $form['extra_item[101][amount][other]'] = $typed;
        $this->client->submit($form);

        self::assertSame([$saved], array_column($this->items(), 'other_package_size_amount'));
        self::assertSame([$saved], array_column($this->items('recurring_order_extra_item'), 'other_package_size_amount'));
    }

    /**
     * @return \Generator<string, array{string, float}>
     */
    public static function validAmounts(): \Generator
    {
        yield 'comma' => ['1,5', 1.5];
        yield 'less than one' => ['0,5', 0.5];
        yield 'without the zero' => [',5', 0.5];
        yield 'point' => ['1.5', 1.5];
        yield 'spaces around' => [' 2 ', 2.0];
    }

    #[DataProvider('invalidAmounts')]
    public function testInvalidAmountIsRefusedAndNothingIsSaved(string $field, string $typed): void
    {
        $this->insertRecurringOrder($this->userId, items: [self::MEAT => 2.0]);

        $form = $this->dayForm();
        $form['item[101][amount][other]'] = '4';
        $form[$field] = $typed;
        $this->client->submit($form);

        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        $this->client->followRedirect();
        $this->assertFlash('danger', 'Objednávku jsme neuložili, některé množství není platné číslo.');
        self::assertSame('', $this->flashes('success'));
        self::assertSame([[self::MEAT, 2.0]], array_map(static fn (array $item): array => [$item['product_id'], $item['other_package_size_amount']], $this->items()));
        self::assertSame([], $this->items('recurring_order_extra_item'));
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function invalidAmounts(): \Generator
    {
        yield 'text' => ['item[100][amount][other]', 'dva'];
        yield 'with a unit' => ['item[100][amount][other]', '2 kg'];
        yield 'two commas' => ['item[100][amount][other]', '1,5,0'];
        yield 'negative' => ['item[100][amount][other]', '-1'];
        yield 'half of a package' => ['item[100][amount][500]', '0,5'];
        yield 'one-time item' => ['extra_item[100][amount][other]', 'dva'];
        yield 'package of a one-time item' => ['extra_item[100][amount][500]', 'x'];
    }

    public function testClearingEverythingRemovesTheOrder(): void
    {
        $this->insertRecurringOrder($this->userId, items: [self::MEAT => 1.0]);

        $form = $this->dayForm();
        $form['item[100][amount][other]'] = '0';
        $this->client->submit($form);

        self::assertSame(['regular' => 0, 'extra' => 0], $this->savedItemCounts());
    }

    public function testOneTimeItems(): void
    {
        $this->insertRecurringOrder($this->userId, items: [self::MEAT => 1.0]);

        $form = $this->dayForm();
        $form['extra_item[101][amount][other]'] = '6';
        $form['extra_item[101][note]'] = 'oslava';
        $this->client->submit($form);

        self::assertSame(['regular' => 1, 'extra' => 1], $this->savedItemCounts());
        self::assertSame([
            ['product_id' => 101, 'packages' => '[]', 'other_package_size_amount' => 6.0, 'note' => 'oslava', 'is_sliced' => true, 'is_packed' => false],
        ], $this->items('recurring_order_extra_item'));

        $form = $this->dayForm();
        self::assertSame('6', $this->fieldValue($form, 'extra_item[101][amount][other]'));
        $form['extra_item[101][amount][other]'] = '0';
        $this->client->submit($form);
        self::assertSame(['regular' => 1, 'extra' => 0], $this->savedItemCounts());
    }

    public function testCancelsOnlyTheOrderOfTheDay(): void
    {
        $this->insertRecurringOrder($this->userId, self::TUESDAY);
        $friday = $this->insertRecurringOrder($this->userId, self::FRIDAY);
        $foreign = $this->insertRecurringOrder($this->insertUser('jiny'), self::TUESDAY);

        $this->post('/uzivatel/zrusit-pravidelnou-objednavku/2');

        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        $this->client->followRedirect();
        $this->assertFlash('success', 'Pravidelné objednávání na tento del bylo zrušeno.');
        self::assertEqualsCanonicalizing([$friday, $foreign], $this->connection()->fetchFirstColumn('SELECT id FROM recurring_order'));
        self::assertEqualsCanonicalizing([$friday, $foreign], $this->connection()->fetchFirstColumn('SELECT order_id FROM recurring_order_item'));
    }

    public function testSkipAndUnskip(): void
    {
        $this->insertRecurringOrder($this->userId);

        $this->post('/uzivatel/preskocit-pravidelnou-objednavku/2');
        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        $this->post('/uzivatel/preskocit-pravidelnou-objednavku/2');
        self::assertSame(['2041-03-12 00:00:00'], $this->skips(), 'Skipping twice skips one delivery.');

        $page = self::text($this->openDay()->filter('section.content-section'));
        self::assertStringContainsString('bude přeskočena', $page);
        self::assertStringContainsString('Zrušit přeskočení', $page);

        $this->post('/uzivatel/zrusit-preskoceni-pravidelne-objednavky/2');
        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        self::assertSame([], $this->skips());
        self::assertStringContainsString('Přeskočit příští objednávku', self::text($this->openDay()->filter('section.content-section')));
    }

    /**
     * SUSPECTED BUG: after the deadline "skip the next one" means the delivery of the next week (2041-03-19), but the cron
     * only looks whether any skip is active, so it leaves out also the due order (2041-03-12) it has not processed yet.
     */
    public function testSkipAfterTheDeadlineAlsoCancelsTheDueOrder(): void
    {
        $this->insertRecurringOrder($this->userId);
        $this->freezeTime('2041-03-10 12:05:00');

        $this->post('/uzivatel/preskocit-pravidelnou-objednavku/2');
        self::assertSame(['2041-03-19 00:00:00'], $this->skips());

        self::assertSame([], $this->trigger());
    }

    /**
     * @param array<mixed> $values
     */
    #[DataProvider('otherShapesOfTheForm')]
    public function testFormOfAnotherShapeIsRefused(array $values): void
    {
        $this->insertRecurringOrder($this->userId);
        $before = $this->items();

        foreach (['item', 'extra_item'] as $field) {
            $this->post('/uzivatel/pravidelne-objednavky?day=2', [$field => $values]);
            $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
            $this->client->followRedirect();
            $this->assertFlash('danger', 'Objednávku jsme neuložili');
        }

        self::assertSame($before, $this->items());
        self::assertSame([], $this->items('recurring_order_extra_item'));
    }

    /**
     * @return \Generator<string, array{array<mixed>}>
     */
    public static function otherShapesOfTheForm(): \Generator
    {
        yield 'text instead of an item' => [[self::MEAT => 'x']];
        yield 'without the amount' => [[self::MEAT => ['note' => '']]];
        yield 'text instead of amounts' => [[self::MEAT => ['amount' => '2']]];
        yield 'list instead of an amount' => [[self::MEAT => ['amount' => ['other' => ['2']]]]];
        yield 'unknown size' => [[self::MEAT => ['amount' => ['velke' => '2']]]];
        yield 'too big size' => [[self::MEAT => ['amount' => ['99999999999' => '2']]]];
        yield 'list instead of a note' => [[self::MEAT => ['amount' => ['other' => '2'], 'note' => ['x']]]];
        yield 'text instead of a product' => [['maso' => ['amount' => ['other' => '2'], 'note' => '']]];
        yield 'too big product' => [['99999999999' => ['amount' => ['other' => '2'], 'note' => '']]];
    }

    public function testCopiesToAnotherDay(): void
    {
        $this->insertRecurringOrder($this->userId, items: [
            self::MEAT => ['packages' => '[{"sizeG":500,"amount":2}]', 'other_package_size_amount' => 1.5, 'note' => 'tenké', 'is_sliced' => true, 'is_packed' => true],
        ]);

        $this->client->submit($this->openDay()->filter('button[name="target_day"][value="5"]')->form());

        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        $this->client->followRedirect();
        $this->assertFlash('success', 'Pravidelná objednávka byla úspěšně zkopírována.');
        $item = ['product_id' => 100, 'packages' => '[{"sizeG":500.0,"amount":2}]', 'other_package_size_amount' => 1.5, 'note' => 'tenké', 'is_sliced' => true, 'is_packed' => true];
        self::assertSame([$item], $this->items(day: self::FRIDAY));
        self::assertSame([true], array_column($this->items(day: self::TUESDAY), 'is_packed'));
    }

    /**
     * Boxxi serves the postal code also on Wednesday, but the place does not: the cron would never create the order.
     */
    public function testDayWithoutDeliveryOfThePlaceIsNotOfferedNorSaved(): void
    {
        $this->useCoolBalik(['Tuesday', 'Wednesday', 'Friday']);
        $this->insertRecurringOrder($this->userId);

        $crawler = $this->openDay();
        self::assertSame(['2', '5'], $crawler->filter('.calendars-picking a')->each(
            static fn (Crawler $link): string => substr((string) $link->attr('href'), -1),
        ));
        self::assertSame(['5'], array_values(array_unique($crawler->filter('button[name="target_day"]')->each(static fn (Crawler $button): string => (string) $button->attr('value')))));

        $page = $this->openDay(3);
        self::assertStringContainsString('V tento den k vám nerozvážíme', self::text($page->filter('section.content-section')));
        self::assertCount(0, $page->filter('input[name^="item["]'));

        $items = [self::MEAT => ['amount' => ['other' => '2'], 'note' => '']];
        foreach ([['item' => $items], ['extra_item' => $items]] as $values) {
            foreach (['3', '9'] as $day) {
                $this->post('/uzivatel/pravidelne-objednavky?day=' . $day, $values);
                $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky');
                $this->client->followRedirect();
                $this->assertFlash('warning', 'v tento den k vám nerozvážíme');
                self::assertSame('', $this->flashes('success'));
            }
        }

        $this->post('/uzivatel/kopirovat-pravidelnou-objednavku', ['source_day' => '2', 'target_day' => '3']);
        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        $this->client->followRedirect();
        $this->assertFlash('warning', 'v tento den k vám nerozvážíme');
        self::assertSame('', $this->flashes('success') . $this->flashes('danger'));

        self::assertSame([self::TUESDAY], $this->savedDays());
    }

    #[DataProvider('messagesSavingAnOrder')]
    public function testHandlersRefuseDayWithoutDelivery(string $message): void
    {
        $this->useCoolBalik();
        $items = [self::MEAT => ['amount' => ['other' => '2'], 'note' => '']];

        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new $message($this->userId, 3, $items));
            self::fail('The order was saved.');
        } catch (HandlerFailedException $exception) {
            self::assertCount(1, $exception->getWrappedExceptions(RecurringOrderDayWithoutDelivery::class));
        }

        self::assertSame([], $this->savedDays());
    }

    /**
     * @return \Generator<string, array{class-string<SaveRecurringOrder|SaveRecurringOrderExtras>}>
     */
    public static function messagesSavingAnOrder(): \Generator
    {
        yield 'items' => [SaveRecurringOrder::class];
        yield 'one-time items' => [SaveRecurringOrderExtras::class];
    }

    /**
     * The place is found again by the postal code, the order made for the days of the previous one stays.
     */
    public function testOrderOnADayWithoutDeliveryAfterAChangeOfThePlace(): void
    {
        $this->insertRecurringOrder($this->userId, 3);
        $this->queueCoolBalikAreas();
        $this->connection()->update('"user"', ['preferred_place_id' => self::PLACE_SHOP, 'delivery_zip' => '60200'], ['id' => $this->userId]);

        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');
        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky');
        $warning = $this->client->followRedirect()->filter('section.content-section .alert-warning');

        self::assertSame(self::PLACE_COOL_BALIK, $this->fetchColumnInt('user', $this->userId, 'preferred_place_id'));
        self::assertStringContainsString('na den, kdy k vám nerozvážíme: Středa. Tato objednávka se nevytvoří.', self::text($warning));
        self::assertStringContainsString('Jednorázové položky se nekopírují, zadejte je prosím u nového dne znovu.', self::text($warning));

        // The customer can move it to another day and cancel it
        $crawler = $this->client->click($warning->filter('a')->link());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Přeskočit příští objednávku', self::text($crawler->filter('section.content-section')));
        $this->client->submit($crawler->filter('button[name="target_day"]')->first()->form());
        $this->client->followRedirect();
        $this->assertFlash('success', 'Pravidelná objednávka byla úspěšně zkopírována.');
        $this->post('/uzivatel/zrusit-pravidelnou-objednavku/3');

        self::assertSame([self::TUESDAY], $this->savedDays());
        self::assertStringNotContainsString('nerozvážíme', self::text($this->openDay()->filter('section.content-section')));
    }

    public function testMissingAddressIsRequiredFirst(): void
    {
        $this->connection()->update('"user"', ['delivery_street' => null], ['id' => $this->userId]);

        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');

        $this->assertRedirectsTo('/uzivatel/upravit-muj-ucet');
        $this->client->followRedirect();
        $this->assertFlash('warning', 'vyplňte si doručovací adresu');
    }

    public function testPreferredPlaceIsDetectedFromThePostalCode(): void
    {
        foreach ([null, self::PLACE_SHOP] as $placeId) {
            $this->connection()->update('"user"', ['preferred_place_id' => $placeId], ['id' => $this->userId]);

            $this->client->request('GET', '/uzivatel/pravidelne-objednavky');

            $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky');
            self::assertSame(self::PLACE_OWN_DELIVERY, $this->fetchColumnInt('user', $this->userId, 'preferred_place_id'));
        }

        $this->queueCoolBalikAreas();
        $this->connection()->update('"user"', ['preferred_place_id' => null, 'delivery_zip' => '60200'], ['id' => $this->userId]);
        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');
        self::assertSame(self::PLACE_COOL_BALIK, $this->fetchColumnInt('user', $this->userId, 'preferred_place_id'));
    }

    public function testBoxxiOutageWhenThePlaceIsNotKnown(): void
    {
        HttpMock::queue(new MockResponse('', ['http_code' => 503]));

        foreach ([null, self::PLACE_SHOP] as $placeId) {
            $this->connection()->update('"user"', ['preferred_place_id' => $placeId, 'delivery_zip' => '60200'], ['id' => $this->userId]);

            $this->client->request('GET', '/uzivatel/pravidelne-objednavky');

            $this->assertRedirectsTo('/uzivatel/muj-ucet');
            $this->client->followRedirect();
            $this->assertFlash('warning', 'nedaří ověřit, kdy na vaši adresu rozvážíme');
            self::assertSame($placeId, $this->fetchRow('user', $this->userId)['preferred_place_id']);
        }
    }

    public function testBoxxiOutageDoesNotStopChangesOfAnExistingOrder(): void
    {
        HttpMock::queue(new MockResponse('', ['http_code' => 503]));
        $this->connection()->update('"user"', ['preferred_place_id' => self::PLACE_COOL_BALIK, 'delivery_zip' => '60200'], ['id' => $this->userId]);
        $this->insertRecurringOrder($this->userId, items: [self::MEAT => 1.0]);

        $form = $this->dayForm();
        $this->assertFlash('warning', 'nedaří ověřit, kdy na vaši adresu rozvážíme');
        self::assertCount(0, $this->client->getCrawler()->filter('.calendars-picking a'), 'No day is offered as checked.');
        $form['item[100][amount][other]'] = '3';
        $this->client->submit($form);

        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky?day=2');
        self::assertSame([3.0], array_column($this->items(), 'other_package_size_amount'));
    }

    /**
     * "602 00" is accepted by the profile form and saved with the space
     */
    public function testPostalCodeWithASpaceIsServed(): void
    {
        $this->queueCoolBalikAreas();
        $this->connection()->update('"user"', ['preferred_place_id' => self::PLACE_SHOP, 'delivery_zip' => '602 00'], ['id' => $this->userId]);

        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');
        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky');
        self::assertSame(self::PLACE_COOL_BALIK, $this->fetchColumnInt('user', $this->userId, 'preferred_place_id'));

        self::assertSame(['2', '5'], $this->openDay()->filter('.calendars-picking a')->each(
            static fn (Crawler $link): string => substr((string) $link->attr('href'), -1),
        ));
    }

    /**
     * The delivery is agreed with the shop, a place switched off for a while must not change it.
     */
    public function testDeactivatedDeliveryIsExplainedAndNotReplaced(): void
    {
        $this->insertRecurringOrder($this->userId);
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_OWN_DELIVERY]);

        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertFlash('warning', 'Váš způsob dodání teď není v provozu');

        $this->post('/uzivatel/preskocit-pravidelnou-objednavku/2');
        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky');
        self::assertSame(self::PLACE_OWN_DELIVERY, $this->fetchColumnInt('user', $this->userId, 'preferred_place_id'));
    }

    public function testDeactivatedShopIsReplacedByTheDeliveryToTheAddress(): void
    {
        $this->connection()->update('"user"', ['preferred_place_id' => self::PLACE_SHOP], ['id' => $this->userId]);
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_SHOP]);

        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');
        $this->assertRedirectsTo('/uzivatel/pravidelne-objednavky');
        self::assertSame(self::PLACE_OWN_DELIVERY, $this->fetchColumnInt('user', $this->userId, 'preferred_place_id'));
    }

    public function testDeactivatedDeliveryIsNotAssigned(): void
    {
        $this->queueCoolBalikAreas();
        $this->connection()->update('"user"', ['preferred_place_id' => self::PLACE_SHOP], ['id' => $this->userId]);
        $this->connection()->update('place', ['active_flag' => 0], ['id' => self::PLACE_OWN_DELIVERY]);

        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');
        $this->assertRedirectsTo('/uzivatel/upravit-muj-ucet');
        self::assertSame(self::PLACE_SHOP, $this->fetchColumnInt('user', $this->userId, 'preferred_place_id'));
    }

    public function testAddressWithoutDelivery(): void
    {
        $this->queueCoolBalikAreas();
        $this->connection()->update('"user"', ['preferred_place_id' => null, 'delivery_zip' => '11000'], ['id' => $this->userId]);
        $this->client->request('GET', '/uzivatel/pravidelne-objednavky');
        $this->assertRedirectsTo('/uzivatel/upravit-muj-ucet');
        $this->client->followRedirect();
        $this->assertFlash('warning', 'Na vámi vyplněnou doručovací adresu bohužel nerozvážíme');
    }

    /**
     * @param list<string> $days served by Boxxi, the place delivers on Tuesday and Friday
     */
    private function useCoolBalik(array $days = ['Tuesday', 'Friday']): void
    {
        $this->queueCoolBalikAreas([60200 => $days]);
        $this->connection()->update('"user"', ['preferred_place_id' => self::PLACE_COOL_BALIK, 'delivery_zip' => '60200'], ['id' => $this->userId]);
    }

    /**
     * @return list<mixed>
     */
    private function savedDays(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT day_of_week FROM recurring_order WHERE user_id = :id ORDER BY day_of_week', ['id' => $this->userId]);
    }

    private function openDay(int $day = self::TUESDAY): Crawler
    {
        $crawler = $this->client->request('GET', '/uzivatel/pravidelne-objednavky?day=' . $day);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function dayForm(int $day = self::TUESDAY): Form
    {
        return $this->openDay($day)->filter('form[action="/uzivatel/pravidelne-objednavky?day=' . $day . '"]')->form();
    }

    private function fieldValue(Form $form, string $name): mixed
    {
        $field = $form[$name];
        self::assertInstanceOf(FormField::class, $field);

        return $field->getValue();
    }

    private function untick(Form $form, string $name): void
    {
        $field = $form[$name];
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->untick();
    }

    /**
     * @return list<string> product ids in the order of the page
     */
    private function offeredProducts(Crawler $crawler, string $prefix): array
    {
        return $crawler->filter('input[name^="' . $prefix . '["][name$="[amount][other]"]')->each(
            static fn (Crawler $input): string => (string) preg_replace('/^\w+\[(\d+)].*$/', '$1', (string) $input->attr('name')),
        );
    }

    /**
     * Items of the user's order of the day, by product id.
     *
     * @return list<array<string, mixed>>
     */
    private function items(string $table = 'recurring_order_item', int $day = self::TUESDAY): array
    {
        return $this->connection()->fetchAllAssociative(
            sprintf('SELECT i.product_id, i.packages, i.other_package_size_amount, i.note, i.is_sliced, i.is_packed
                FROM %s i JOIN recurring_order o ON o.id = i.order_id
                WHERE o.user_id = :user AND o.day_of_week = :day ORDER BY i.product_id', $table),
            ['user' => $this->userId, 'day' => $day],
        );
    }

    /**
     * @return array{regular: int, extra: int}
     */
    private function savedItemCounts(): array
    {
        return ['regular' => count($this->items()), 'extra' => count($this->items('recurring_order_extra_item'))];
    }

    /**
     * @return list<mixed>
     */
    private function skips(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT skip_until FROM recurring_order_skip WHERE user_id = :id AND day_of_week = 2', ['id' => $this->userId]);
    }
}
