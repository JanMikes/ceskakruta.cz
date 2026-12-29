<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Exceptions;

/**
 * Pohoda answered, but did not accept the document. The message is Pohoda's own reason.
 */
final class PohodaRefusedDocument extends PohodaRequestFailed
{
}
