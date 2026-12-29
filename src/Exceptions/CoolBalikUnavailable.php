<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Exceptions;

/**
 * Boxxi did not answer, so it is not known where and when CoolBalík delivers.
 */
final class CoolBalikUnavailable extends \RuntimeException
{
    public const MESSAGE_FOR_CUSTOMER = 'Omlouváme se, teď se nám nedaří ověřit, kdy na vaši adresu rozvážíme. Zkuste to prosím za pár minut znovu.';
}
