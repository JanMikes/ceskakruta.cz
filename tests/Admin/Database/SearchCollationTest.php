<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\Database;

use CeskaKruta\Web\Tests\Support\AdminWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Characterization for the migration to PostgreSQL: LIKE of MariaDB ignores letter case and accents (utf8mb3_general_ci).
 */
final class SearchCollationTest extends AdminWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    #[DataProvider('userSearches')]
    public function testUserSearchIgnoresCaseAndAccents(string $search): void
    {
        $id = $this->insert('user', [
            'email' => 'Zelenka@Hledani.test',
            'name' => 'Žaneta Řeřichová',
            'phone' => '+420 601 222 333',
            'company_name' => 'Uzenářství Ďáblík',
        ]);

        self::assertSame([$id], $this->listedIds($this->client->request('GET', '/admin/uzivatele', ['search' => $search])));
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function userSearches(): \Generator
    {
        yield 'e-mail in lower case' => ['zelenka@hledani'];
        yield 'e-mail with accents' => ['zélenka@hledání'];
        yield 'name in lower case' => ['žaneta řeřichová'];
        yield 'name without accents' => ['zaneta rerichova'];
        yield 'name in capitals without accents' => ['RERICHOVA'];
        yield 'wrong accents' => ['rěříchova'];
        yield 'company without accents' => ['uzenarstvi dablik'];
        yield 'phone with spaces' => ['601 222'];
    }

    #[DataProvider('customerNames')]
    public function testOrderFilterByCustomerIgnoresCaseAndAccents(string $search): void
    {
        $id = $this->insert('order', ['place_id' => 1, 'date' => '2024-06-20', 'email' => 'x@hledani.test', 'phone' => '1', 'note' => '', 'name' => 'Šárka Čížková', 'price_total' => 100]);

        self::assertSame([$id], $this->listedIds($this->client->request('GET', '/admin/objednavky', ['customer_name' => $search])));
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function customerNames(): \Generator
    {
        yield 'exact' => ['Šárka Čížková'];
        yield 'lower case' => ['šárka čížk'];
        yield 'without accents' => ['sarka cizkova'];
        yield 'capitals' => ['ČÍŽKOVÁ'];
    }

    /**
     * SUSPECTED BUG: `%` and `_` typed by the user are not escaped, they work as wildcards.
     */
    public function testWildcardsAreNotEscaped(): void
    {
        $id = $this->insert('user', ['email' => 'petr.novak@hledani.test', 'name' => 'Petr']);

        foreach (['petr_novak@hledani', 'petr%hledani'] as $search) {
            self::assertSame([$id], $this->listedIds($this->client->request('GET', '/admin/uzivatele', ['search' => $search])), $search);
        }
    }
}
