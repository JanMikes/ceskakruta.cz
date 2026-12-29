<?php

declare(strict_types=1);

namespace CeskaKruta\Web\MessageHandler;

use CeskaKruta\Web\Entity\RecurringOrder;
use CeskaKruta\Web\Entity\RecurringOrderItem;
use CeskaKruta\Web\Exceptions\InvalidRecurringOrderAmount;
use CeskaKruta\Web\Exceptions\RecurringOrderDayWithoutDelivery;
use CeskaKruta\Web\Message\SaveRecurringOrder;
use CeskaKruta\Web\Repository\RecurringOrderRepository;
use CeskaKruta\Web\Services\RecurringOrderDays;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrderAmount;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SaveRecurringOrderHandler
{
    public function __construct(
        private RecurringOrderRepository $recurringOrderRepository,
        private RecurringOrderDays $recurringOrderDays,
    ) {
    }

    /**
     * @throws InvalidRecurringOrderAmount
     * @throws RecurringOrderDayWithoutDelivery
     */
    public function __invoke(SaveRecurringOrder $message): void
    {
        $this->recurringOrderDays->assertDelivered($message->userId, $message->dayOfWeek);

        // Load existing order for this user/day or create new one
        $orders = $this->recurringOrderRepository->getForUserByDay($message->userId);
        $order = $orders[$message->dayOfWeek] ?? new RecurringOrder(
            Uuid::uuid7(),
            $message->userId,
            $message->dayOfWeek,
        );

        // Build a map of existing items by productId
        $existingItems = [];
        foreach ($order->items as $item) {
            $existingItems[$item->productId] = $item;
        }

        // Process incoming items
        foreach ($message->items as $productId => $itemData) {
            $amount = RecurringOrderAmount::fromForm($itemData['amount']);
            $note = '';
            $isSliced = false;
            $isPacked = false;

            if (isset($itemData['note'])) {
                // The column has 255 characters, the textarea does not let the customer write more
                $note = mb_substr($itemData['note'], 0, 255);
            }

            if (isset($itemData['is_sliced'])) {
                $isSliced = (bool) $itemData['is_sliced'];
            }

            if (isset($itemData['is_packed'])) {
                $isPacked = (bool) $itemData['is_packed'];
            }

            if ($amount->isZero()) {
                continue;
            }

            if (isset($existingItems[$productId])) {
                // Update existing item
                $item = $existingItems[$productId];
                $item->change(
                    packages: $amount->packages,
                    otherPackageSizeAmount: $amount->other,
                    note: $note,
                    isSliced: $isSliced,
                    isPacked: $isPacked,
                );
                unset($existingItems[$productId]);
                continue;
            }

            // Create and add new item
            new RecurringOrderItem(
                Uuid::uuid7(),
                $order,
                (int) $productId,
                $amount->packages,
                otherPackageSizeAmount: $amount->other,
                isSliced: $isSliced,
                isPacked: $isPacked,
                note: $note,
            );
        }

        // Remove any items the user has cleared out
        foreach ($existingItems as $itemToRemove) {
            $order->removeItem($itemToRemove);
        }

        if (count($order->items) === 0) {
            $this->recurringOrderRepository->remove($order);
            return;
        }

        $this->recurringOrderRepository->save($order);
    }
}
