<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value\RecurringOrder;

use CeskaKruta\Web\Exceptions\InvalidRecurringOrderAmount;
use CeskaKruta\Web\Value\PackageAmount;

/**
 * Amount of one product as the customer typed it into the form of a recurring order.
 */
readonly final class RecurringOrderAmount
{
    /**
     * @param list<PackageAmount> $packages
     */
    private function __construct(
        public array $packages,
        public float $other,
    ) {
    }

    /**
     * @param array<string, string> $fields size of the package in grams => number of packages, `other` => kg or pieces
     *
     * @throws InvalidRecurringOrderAmount
     */
    public static function fromForm(array $fields): self
    {
        $packages = [];
        $other = 0.0;

        foreach ($fields as $size => $value) {
            $value = trim($value);

            // An emptied field = nothing
            if ($value === '') {
                continue;
            }

            // The same rule is in weight_calculator_controller.js
            if (preg_match($size === 'other' ? '/^(\d{1,6}([.,]\d*)?|[.,]\d+)$/D' : '/^\d{1,6}$/D', $value) !== 1) {
                throw new InvalidRecurringOrderAmount();
            }

            if ($size === 'other') {
                $other = (float) str_replace(',', '.', $value);
            } elseif ((int) $value > 0) {
                $packages[] = new PackageAmount(sizeG: (int) $size, amount: (int) $value);
            }
        }

        return new self($packages, $other);
    }

    public function isZero(): bool
    {
        return $this->packages === [] && $this->other === 0.0;
    }
}
