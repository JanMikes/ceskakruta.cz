<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value\RecurringOrder;

/**
 * Known problem of the customer's record: the order can not be created until somebody corrects the record.
 */
enum RecurringOrderProblem: string
{
    case CustomerInactive = 'customer_inactive';
    case NoPlace = 'no_active_preferred_place';
    case DayWithoutDelivery = 'place_does_not_deliver_on_the_day';
    case NoDeliveryAddress = 'incomplete_delivery_address';
    case InvalidEmail = 'invalid_email';
}
