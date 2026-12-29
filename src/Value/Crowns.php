<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value;

/**
 * Whole crowns from a price calculation, halves up.
 *
 * round() alone is not enough since PHP 8.4: it no longer pre-rounds, so 50 Kč × 1.15 kg (57.49999999999999 as a float)
 * gives 57 instead of 58. Rounding to 10 decimals first removes the float noise and keeps the prices of PHP 8.2.
 */
final class Crowns
{
    public static function round(float|int $amount): int
    {
        return (int) round(round($amount, 10));
    }
}
