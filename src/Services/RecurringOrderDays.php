<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use CeskaKruta\Web\Exceptions\RecurringOrderDayWithoutDelivery;
use CeskaKruta\Web\Query\GetPlaces;
use CeskaKruta\Web\Value\Place;
use Doctrine\DBAL\Connection;

/**
 * Weekdays of recurring orders against the days of the preferred place, the only ones the cron can create an order for.
 */
readonly final class RecurringOrderDays
{
    public function __construct(
        private Connection $connection,
        private GetPlaces $getPlaces,
    ) {
    }

    /**
     * @throws RecurringOrderDayWithoutDelivery
     */
    public function assertDelivered(int $userId, int $dayOfWeek): void
    {
        if ($this->preferredPlace($userId)?->deliversOn($dayOfWeek) === false) {
            throw new RecurringOrderDayWithoutDelivery();
        }
    }

    /**
     * Existing recurring orders of the customer that will never be created, e.g. after a change of the place.
     *
     * @return list<int> days of week
     */
    public function withoutDelivery(int $userId): array
    {
        $place = $this->preferredPlace($userId);

        if ($place === null) {
            return [];
        }

        /** @var list<int> $days */
        $days = $this->connection->fetchFirstColumn('
            SELECT DISTINCT ro.day_of_week FROM recurring_order ro
            WHERE ro.user_id = :userId
                AND (EXISTS (SELECT 1 FROM recurring_order_item roi WHERE roi.order_id = ro.id)
                    OR EXISTS (SELECT 1 FROM recurring_order_extra_item roei WHERE roei.order_id = ro.id))
            ORDER BY ro.day_of_week
        ', ['userId' => $userId]);

        return array_values(array_filter($days, static fn (int $day): bool => !$place->deliversOn($day)));
    }

    /**
     * @return null|Place null = not chosen or not active, that is another problem
     */
    private function preferredPlace(int $userId): null|Place
    {
        $placeId = $this->connection->fetchOne('SELECT preferred_place_id FROM "user" WHERE id = :id', ['id' => $userId]);

        return is_int($placeId) ? $this->getPlaces->all()[$placeId] ?? null : null;
    }
}
