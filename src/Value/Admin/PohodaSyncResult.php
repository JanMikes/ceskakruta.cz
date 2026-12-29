<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value\Admin;

/**
 * What `SendOrderToPohoda` found out, the order is in Pohoda in both cases.
 */
enum PohodaSyncResult
{
    case Created;

    /** Pohoda already had the number of the order and left its document as it was */
    case AlreadyThere;
}
