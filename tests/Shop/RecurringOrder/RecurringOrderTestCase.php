<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\RecurringOrder;

use CeskaKruta\Web\Message\ProcessDueRecurringOrders;
use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrdersRun;
use Monolog\Handler\TestHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Customers use the own delivery (place 20) with orders closed 2 days before the delivery at 12:00,
 * so for Tuesday 2041-03-12 (ISO week 11) on Sunday 2041-03-10 12:00. The frozen dates must be in the real future:
 * GetColdProductsCalendar skips weeks before the real today (`new DateTimeImmutable()`).
 */
abstract class RecurringOrderTestCase extends ShopWebTestCase
{
    protected const TUESDAY = 2;
    protected const FRIDAY = 5;
    protected const PASSWORD = 'recurring-password';
    protected const TOM_TURKEY = 47; // Krocan celý, 123 Kč/kg

    protected TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logs = new TestHandler();

        $this->insertOwnDeliveryPlace(2, '12:00:00');
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    protected function insertUser(string $name, array $columns = []): int
    {
        return $this->insert('user', $columns + [
            'name' => $name,
            'email' => $name . '@recurring.test',
            'password' => md5('test1' . self::PASSWORD . 'test2'),
            'phone' => '+420600111222',
            'preferred_place_id' => self::PLACE_OWN_DELIVERY,
            'delivery_street' => 'Hlavní 1',
            'delivery_city' => 'Ostrava',
            'delivery_zip' => '700 30',
            'company_invoicing' => 0,
            'allow_wholesale' => 1,
        ]);
    }

    /**
     * @param array<int, float|array<string, scalar>> $items product id => kg/pieces, or columns of the item
     *
     * @return string UUID
     */
    protected function insertRecurringOrder(int $userId, int $dayOfWeek = self::TUESDAY, null|string $lastOrderedAt = null, array $items = [self::MEAT => 2.0]): string
    {
        $id = $this->uuid();
        $this->connection()->insert('recurring_order', [
            'id' => $id,
            'user_id' => $userId,
            'day_of_week' => $dayOfWeek,
            'last_ordered_at' => $lastOrderedAt,
        ]);

        foreach ($items as $productId => $item) {
            $this->insertItem('recurring_order_item', $id, $productId, $item);
        }

        return $id;
    }

    /**
     * @param float|array<string, scalar> $item
     */
    protected function insertItem(string $table, string $orderId, int $productId, float|array $item): void
    {
        $this->connection()->insert($table, (is_array($item) ? $item : ['other_package_size_amount' => $item]) + [
            'id' => $this->uuid(),
            'order_id' => $orderId,
            'product_id' => $productId,
            'packages' => '[]',
            'other_package_size_amount' => 0,
            'note' => '',
            'is_sliced' => 0,
            'is_packed' => 0,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function recurringOrder(string $id): array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM recurring_order WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function ordersOfUser(int $userId): array
    {
        return $this->connection()->fetchAllAssociative('SELECT * FROM "order" WHERE user_id = :id ORDER BY id', ['id' => $userId]);
    }

    /**
     * One run of the cron in a new kernel, as every run is a new process.
     *
     * @param null|\Closure(MessageEvent): void $onMail
     */
    protected function runCron(null|\Closure $onMail = null): RecurringOrdersRun
    {
        self::ensureKernelShutdown();
        $this->client = self::createBrowser();

        $this->logs = new TestHandler();
        self::getContainer()->get(LoggerInterface::class)->pushHandler($this->logs);

        if ($onMail !== null) {
            self::getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, $onMail);
        }

        $run = self::getContainer()->get('batch_bus')->dispatch(new ProcessDueRecurringOrders())->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(RecurringOrdersRun::class, $run);

        return $run;
    }

    /**
     * Run without any failure.
     *
     * @return list<string> ids of the recurring orders with a created order
     */
    protected function trigger(): array
    {
        $run = $this->runCron();
        self::assertTrue($run->isSuccessful());
        self::assertFalse($run->anotherRunInProgress);

        return $run->created;
    }

    private function uuid(): string
    {
        return self::stringValue($this->connection()->fetchOne('SELECT gen_random_uuid()'));
    }
}
