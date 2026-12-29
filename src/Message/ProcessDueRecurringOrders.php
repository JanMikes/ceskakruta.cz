<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Message;

/**
 * One run of the cron: creates the orders whose ordering deadline has passed, result: RecurringOrdersRun.
 * Handled only by `batch_bus`, which opens no transaction around the whole run.
 */
readonly final class ProcessDueRecurringOrders
{
}
