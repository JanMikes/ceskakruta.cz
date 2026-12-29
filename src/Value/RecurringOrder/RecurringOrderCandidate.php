<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value\RecurringOrder;

use DateTimeImmutable;

readonly final class RecurringOrderCandidate
{
    public function __construct(
        public string $id,
        public int $userId,
        public int $dayOfWeek,
        public null|DateTimeImmutable $lastOrderedAt,
        public null|string $email, // null = no active customer
        public null|int $preferredPlaceId,
        public bool $hasDeliveryAddress,
    ) {
    }
}
