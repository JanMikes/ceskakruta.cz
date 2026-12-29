<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use CeskaKruta\Web\Exceptions\CouponUsageLimitReached;
use CeskaKruta\Web\Value\Coupon;
use Doctrine\DBAL\Connection;

/**
 * `coupon.usage_limit` = how many orders of all customers together can use the coupon, null = no limit.
 * Orders deleted in the admin do not count.
 */
readonly final class CouponUsage
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @throws CouponUsageLimitReached
     */
    public function assertNotExhausted(Coupon $coupon): void
    {
        if ($coupon->usageLimit === null) {
            return;
        }

        $used = $this->connection->fetchOne('SELECT COUNT(*) FROM "order" WHERE coupon_id = :id AND del_flag = 0', ['id' => $coupon->id]);

        if ($used >= $coupon->usageLimit) {
            throw new CouponUsageLimitReached();
        }
    }

    /**
     * Another order with the same coupon waits until the transaction of this one ends, so the count is right also for two
     * orders at the same time. Call it in the transaction that creates the order, before the coupon is checked.
     */
    public function lock(Coupon $coupon): void
    {
        if ($coupon->usageLimit !== null) {
            $this->connection->executeQuery('SELECT id FROM coupon WHERE id = :id FOR UPDATE', ['id' => $coupon->id]);
        }
    }
}
