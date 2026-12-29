<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value\RecurringOrder;

use CeskaKruta\Web\Exceptions\InvalidRecurringOrderAmount;

/**
 * Items of the recurring order form, as SaveRecurringOrder and SaveRecurringOrderExtras need them.
 */
final class RecurringOrderItemsInput
{
    private const MAX_INTEGER = 2_147_483_647;

    /**
     * @param array<mixed> $fields product id => fields of the product
     *
     * @return array<int, array{amount: array<string, string>, note: null|string, is_sliced: bool, is_packed: bool}>
     *
     * @throws InvalidRecurringOrderAmount
     */
    public static function fromForm(array $fields): array
    {
        $items = [];

        foreach ($fields as $productId => $item) {
            $amount = is_array($item) ? ($item['amount'] ?? null) : null;
            $note = is_array($item) ? ($item['note'] ?? null) : null;

            if (!is_int($productId) || $productId < 1 || $productId > self::MAX_INTEGER || !is_array($amount) || ($note !== null && !is_string($note))) {
                throw new InvalidRecurringOrderAmount();
            }

            foreach ($amount as $size => $value) {
                if (!is_string($value) || ($size !== 'other' && (!is_int($size) || $size < 1 || $size > self::MAX_INTEGER))) {
                    throw new InvalidRecurringOrderAmount();
                }
            }

            /** @var array<string, string> $amount */
            RecurringOrderAmount::fromForm($amount);

            $items[$productId] = [
                'amount' => $amount,
                'note' => $note,
                'is_sliced' => (bool) ($item['is_sliced'] ?? false),
                'is_packed' => (bool) ($item['is_packed'] ?? false),
            ];
        }

        return $items;
    }
}
