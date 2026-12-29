<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin;

use CeskaKruta\Web\Tests\Support\AdminWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProviderExternal;

/**
 * Every admin page loads for an admin — the top level TODO list of the whole migration.
 */
final class AdminPagesSmokeTest extends AdminWebTestCase
{
    #[DataProviderExternal(AdminPages::class, 'htmlPagesProvider')]
    public function testPageLoads(string $url, null|string $expectedHeading): void
    {
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('h1'), 'Every admin page has exactly one <h1>.');
        self::assertNotSame('', trim($crawler->filter('h1')->text()));

        if ($expectedHeading !== null) {
            self::assertSelectorTextContains('h1', $expectedHeading);
        }
    }

    /**
     * Orders, users and recurring orders keep a place and products that are not active any more.
     */
    #[DataProviderExternal(AdminPages::class, 'htmlPagesProvider')]
    public function testPageLoadsWithDeactivatedPlacesAndProducts(string $url, null|string $expectedHeading): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->insert('recurring_order', ['id' => '01890000-0000-7000-8000-000000000001', 'user_id' => 2, 'day_of_week' => 2]);
        $connection->insert('recurring_order_item', [
            'id' => '01890000-0000-7000-8000-000000000002', 'order_id' => '01890000-0000-7000-8000-000000000001', 'product_id' => 100,
            'packages' => '[]', 'other_package_size_amount' => 2, 'note' => '', 'is_sliced' => 0, 'is_packed' => 0,
        ]);
        $connection->executeStatement('UPDATE place SET active_flag = 0');
        $connection->executeStatement('UPDATE product SET active_flag = 0');
        $this->loginAsAdmin();

        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', (string) $expectedHeading);
    }

    public function testOrdersExportDownloadsCsv(): void
    {
        $this->loginAsAdmin();

        $this->client->request('GET', '/admin/objednavky/export.csv');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
    }
}
