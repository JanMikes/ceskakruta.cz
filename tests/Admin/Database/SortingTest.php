<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\Database;

use CeskaKruta\Web\Tests\Support\AdminWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Characterization for the migration to PostgreSQL: MariaDB sorts NULL as the lowest value (last in DESC, first in ASC),
 * PostgreSQL the other way round. Names are sorted by utf8mb3_general_ci: no case, no accents and no Czech "ch".
 */
final class SortingTest extends AdminWebTestCase
{
    use ClockSensitiveTrait;

    /** Names in the order of general_ci; the Czech order would be Cukr, Čaj, …, Hrách, Chléb, Rýže, Řepa, … */
    private const SORTED_NAMES = ['1 vejce', 'ananas', 'Banán', 'Čaj', 'Chléb', 'Cukr', 'Dort', 'Hrách', 'Řepa', 'Rýže', 'Šunka', 'Sýr', 'Zelí', 'Žito'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    /**
     * New rows have no `order` until they are moved.
     *
     * @param array<string, scalar> $columns
     */
    #[DataProvider('orderedLists')]
    public function testRowsWithoutOrderAreLast(string $table, string $url, array $columns): void
    {
        $without = $this->insert($table, ['order' => null] + $columns);
        $zero = $this->insert($table, ['order' => 0] + $columns);
        $high = $this->insert($table, ['order' => 900000] + $columns);

        $ids = $this->listedIds($this->client->request('GET', $url));

        self::assertSame($high, $ids[0] ?? null);
        self::assertSame([$zero, $without], array_slice($ids, -2));
    }

    /**
     * @return \Generator<string, array{string, string, array<string, scalar>}>
     */
    public static function orderedLists(): \Generator
    {
        yield 'products' => ['product', '/admin/produkty', ['name' => 'Test', 'type' => 1, 'unit' => 'kg', 'price' => 10]];
        yield 'places' => ['place', '/admin/prodejny', ['name' => 'Test', 'title' => 'Test', 'force_delivery_address' => 0]];
        yield 'vendors' => ['vendor', '/admin/prodejci', ['name' => 'Test']];
        yield 'contents' => ['content', '/admin/texty', ['name' => 'Test', 'code' => 'test', 'text' => 'Test']];
        yield 'sortiment' => ['sortiment', '/admin/sortiment/1', ['name' => 'Test', 'category_id' => 1]];
    }

    public function testActualityWithoutDateIsLast(): void
    {
        $without = $this->insert('actuality', ['date' => null, 'name' => 'Bez data', 'text' => 'x', 'text_full' => 'x']);
        $new = $this->insert('actuality', ['date' => '2099-01-01', 'name' => 'Nová', 'text' => 'x', 'text_full' => 'x']);

        $ids = $this->listedIds($this->client->request('GET', '/admin/aktuality'));

        self::assertSame($new, $ids[0] ?? null);
        self::assertSame($without, $ids[count($ids) - 1] ?? null);
    }

    /**
     * `product_tp_id DESC, product_id ASC`: tom turkeys (2), turkeys (1), everything else (NULL).
     */
    public function testOrderDetailShowsTurkeysBeforeOtherProducts(): void
    {
        $orderId = $this->insert('order', ['place_id' => 1, 'date' => '2024-06-20', 'email' => 'x@razeni.test', 'phone' => '1', 'note' => '', 'name' => 'Řazení', 'price_total' => 100]);
        foreach ([[101, null], [1, 1], [100, null], [47, 2]] as [$productId, $type]) {
            $this->insert('order_item', ['order_id' => $orderId, 'product_id' => $productId, 'product_tp_id' => $type, 'amount' => 1, 'price_per_unit' => 10, 'price_total' => 10, 'price_packing' => 0]);
        }

        $rows = $this->client->request('GET', '/admin/objednavky/' . $orderId)->filter('table tbody tr')->each(static fn (Crawler $row): string => $row->text());
        $names = [];
        foreach ($rows as $row) {
            if (preg_match('/Krocan celý s droby|Krůta celá s droby|Krůtí prsa|Krůtí šunka/u', $row, $matches) === 1) {
                $names[] = $matches[0];
            }
        }

        self::assertSame(['Krocan celý s droby', 'Krůta celá s droby', 'Krůtí prsa', 'Krůtí šunka'], $names);
    }

    public function testRecipesOfAProductAreSortedByName(): void
    {
        $productId = $this->insert('product', ['name' => 'Řazení', 'type' => 1, 'unit' => 'kg', 'price' => 10]);
        $this->insertShuffled('recipe', ['product_id' => $productId]);

        $crawler = $this->client->request('GET', '/admin/produkty/' . $productId . '/recepty');

        self::assertSame(self::SORTED_NAMES, $this->names('recipe', $this->listedIds($crawler)));
    }

    public function testProductChoicesOfBannedProductsAreSortedByName(): void
    {
        $this->connection()->executeStatement('UPDATE product SET active_flag = 0');
        $this->insertShuffled('product', ['type' => 1, 'unit' => 'kg', 'price' => 10]);

        $crawler = $this->client->request('GET', '/admin/uzivatele/' . self::CUSTOMER_ID . '/zakazane-produkty');

        $ids = $crawler->filter('form input[type="checkbox"]')->each(static fn (Crawler $input): int => (int) $input->attr('value'));
        self::assertSame(self::SORTED_NAMES, $this->names('product', array_values($ids)));
    }

    /**
     * Sorted by the computed name (company, else name, else e-mail) and the day.
     */
    public function testRecurringOrdersOverviewIsSortedByCustomer(): void
    {
        self::mockTime(new \DateTimeImmutable('2041-03-08 10:00:00', new \DateTimeZone('Europe/Prague')));
        $this->connection()->executeStatement('DELETE FROM recurring_order');
        foreach (['Žito', 'chléb', 'Čaj', 'Cukr', 'Hrách'] as $i => $name) {
            $userId = $this->insert('user', match ($i) {
                0 => ['email' => 'a@razeni.test', 'name' => 'Aneta', 'company_name' => $name],
                1 => ['email' => $name, 'name' => '', 'company_name' => ''],
                default => ['email' => 'b@razeni.test', 'name' => $name],
            } + ['preferred_place_id' => 1, 'phone' => '1', 'delivery_street' => 'U 1', 'delivery_city' => 'O', 'delivery_zip' => '70030']);
            $orderId = sprintf('00000000-0000-7000-8000-00000000000%d', $i);
            $this->connection()->insert('recurring_order', ['id' => $orderId, 'user_id' => $userId, 'day_of_week' => 2]);
            $this->connection()->insert('recurring_order_item', ['id' => $orderId, 'order_id' => $orderId, 'product_id' => 100, 'packages' => '[]', 'other_package_size_amount' => 1, 'note' => '', 'is_sliced' => 0, 'is_packed' => 0]);
        }

        $crawler = $this->client->request('GET', '/admin/pravidelne-objednavky');

        self::assertSame(['Čaj', 'chléb', 'Cukr', 'Hrách', 'Žito'], $crawler->filter('td[data-label="Zákazník"] strong')->each(static fn (Crawler $name): string => $name->text()));
    }

    /**
     * @param array<string, scalar> $columns
     */
    private function insertShuffled(string $table, array $columns): void
    {
        $names = self::SORTED_NAMES;
        // Fixed "random" order, neither alphabetical nor by id
        usort($names, static fn (string $a, string $b): int => md5($a) <=> md5($b));

        foreach ($names as $name) {
            $this->insert($table, ['name' => $name] + $columns);
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return list<mixed>
     */
    private function names(string $table, array $ids): array
    {
        return array_map(fn (int $id): mixed => $this->fetchRow($table, $id)['name'], $ids);
    }
}
