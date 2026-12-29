<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Exceptions;

final class InvalidRecurringOrderAmount extends \RuntimeException
{
    public const MESSAGE_FOR_CUSTOMER = 'Objednávku jsme neuložili, některé množství není platné číslo. Zadávejte jen čísla, například 2 nebo 1,5. Počet balení musí být celý.';
}
