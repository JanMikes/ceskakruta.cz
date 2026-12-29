<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Exceptions;

/**
 * No answer at all: turned off, blocked or too slow.
 */
final class PohodaUnreachable extends PohodaRequestFailed
{
}
