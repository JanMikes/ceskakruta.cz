<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Exceptions;

/**
 * Place that does not exist, is not active, or is not offered to the customer.
 */
final class PlaceNotAvailable extends \RuntimeException
{
    public const MESSAGE_FOR_CUSTOMER = 'Zvolené místo už není k dispozici, vyberte si prosím jiný způsob doručení.';
}
