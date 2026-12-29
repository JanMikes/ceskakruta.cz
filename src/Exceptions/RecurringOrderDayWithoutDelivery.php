<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Exceptions;

/**
 * The preferred place of the customer does not deliver on the weekday, the recurring order would never be created.
 */
final class RecurringOrderDayWithoutDelivery extends \RuntimeException
{
    public const MESSAGE_FOR_CUSTOMER = 'Je nám líto, ale v tento den k vám nerozvážíme, pravidelnou objednávku na něj nelze uložit. Vyberte prosím jiný den.';
}
