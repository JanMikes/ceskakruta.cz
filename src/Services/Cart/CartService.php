<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Cart;

use CeskaKruta\Web\Exceptions\CoolBalikUnavailable;
use CeskaKruta\Web\FormData\OrderFormData;
use CeskaKruta\Web\Query\GetColdProductsCalendar;
use CeskaKruta\Web\Query\GetCoupon;
use CeskaKruta\Web\Query\GetPlaceClosedDays;
use CeskaKruta\Web\Query\GetPlaces;
use CeskaKruta\Web\Query\GetProducts;
use CeskaKruta\Web\Services\CeskaKrutaDelivery;
use CeskaKruta\Web\Services\CoolBalikDelivery;
use CeskaKruta\Web\Services\OrderPriceCalculator;
use CeskaKruta\Web\Value\Address;
use CeskaKruta\Web\Value\Coupon;
use CeskaKruta\Web\Value\Place;
use CeskaKruta\Web\Value\Price;
use CeskaKruta\Web\Value\ProductInCart;
use CeskaKruta\Web\Value\Week;
use DateTimeImmutable;

readonly final class CartService
{
    public const MESSAGE_UNAVAILABLE_ITEMS_REMOVED = 'Některé zboží ve vašem košíku už nenabízíme, proto jsme ho odebrali. Zkontrolujte si prosím košík.';

    public function __construct(
        private CartStorage $storage,
        private CartPlace $cartPlace,
        private GetProducts $getProducts,
        private GetColdProductsCalendar $getColdProductsCalendar,
        private GetPlaces $getPlaces,
        private CeskaKrutaDelivery $ceskaKrutaDelivery,
        private CoolBalikDelivery $coolBalikDelivery,
        private GetPlaceClosedDays $getPlaceClosedDays,
        private GetCoupon $getCoupon,
    ) {
    }

    public function isMinimalPriceMet(): bool
    {
        return $this->totalPrice()->amount >= $this->getMinimalPrice();
    }

    public function getDeliveryMinimalPrice(): int
    {
        return 1000;
    }

    public function getMinimalPrice(): int
    {
        if ($this->getPlace()?->isDelivery) {
            return $this->getDeliveryMinimalPrice();
        }

        return 0;
    }

    public function itemsCount(): int
    {
        return count($this->getItems());
    }

    public function getPickupPlace(): null|int
    {
        return $this->cartPlace->pickup()?->id;
    }

    public function getDeliveryAddress(): null|Address
    {
        return $this->storage->getDeliveryAddress();
    }

    public function getDate(): null|DateTimeImmutable
    {
        $date = $this->storage->getDate();
        $place = $this->getPlace();

        if ($date === null || $place === null) {
            return null;
        }

        if ($this->isDateAvailable($date, $place->id, alreadyChosen: true) === false) {
            $this->storage->storeDate(null);
            return null;
        }

        return $date;
    }

    public function getPlace(): null|Place
    {
        return $this->cartPlace->chosen();
    }

    public function isChosenPlaceLost(): bool
    {
        return $this->cartPlace->isLost();
    }

    public function getCoupon(): null|Coupon
    {
        $coupon = $this->storage->getCoupon();

        if ($coupon !== null) {
            return $this->getCoupon->oneByCode($coupon);
        }

        return null;
    }

    /**
     * @return list<ProductInCart>
     */
    public function getItems(): array
    {
        $products = $this->getProducts->all();
        $calendar = $this->getColdProductsCalendar->all();
        $items = [];
        $week = $this->getWeek();
        $place = $this->getPlace();
        $placeForcedPack = $place->forcePacking ?? false;
        $unavailable = [];

        foreach ($this->storage->getItems() as $key => $item) {
            $product = $products[$item->productId] ?? null;

            // The product might be inactive already
            if ($product === null) {
                $unavailable[] = $key;
                continue;
            }

            // check calendar, if any of products is not available then remove them
            if ($product->isTurkey === true && ($calendar[$week->year][$week->number][$product->turkeyType ?? 0] ?? null) === null) {
                $unavailable[] = $key;
                continue;
            }

            $items[] = new ProductInCart(
                $item->quantity,
                $product,
                $item->slice,
                $placeForcedPack ?: $item->pack,
                $item->note,
            );
        }

        // Together, the keys are renumbered by a removal
        $this->storage->removeUnavailableItems($unavailable);

        return $items;
    }

    public function areUnavailableItemsRemoved(): bool
    {
        $this->getItems();

        return $this->storage->areUnavailableItemsRemoved();
    }

    /**
     * True only once, for the message to the customer.
     */
    public function takeUnavailableItemsRemoved(): bool
    {
        $isRemoved = $this->areUnavailableItemsRemoved();

        if ($isRemoved) {
            $this->storage->forgetUnavailableItemsRemoved();
        }

        return $isRemoved;
    }

    public function totalItemsPriceWithoutDiscount(): Price
    {
        $totalPrice = new Price(0);

        foreach ($this->getItems() as $item) {
            $product = $item->product;
            $unitPrice = $product->price();
            $totalPrice = $totalPrice->add((int) ($item->quantity * $unitPrice));

            if ($item->pack === true) {
                $totalPrice = $totalPrice->add($product->packPrice ?? 0);
            }
        }

        return $totalPrice;
    }

    public function totalPriceWithoutDiscount(): Price
    {
        $totalPrice = $this->totalItemsPriceWithoutDiscount();

        if ($totalPrice->amount > 0 && $this->getDeliveryAddress() !== null && $this->getDeliveryPlace() !== null) {
            $totalPrice = $totalPrice->add($this->getPackingPrice());

            if ($this->isFreeDelivery() === false) {
                $totalPrice = $totalPrice->add($this->getDeliveryPrice());
            }
        }

        return $totalPrice;
    }

    public function totalPrice(): Price
    {
        return OrderPriceCalculator::totalPrice(
            $this->getItems(),
            $this->getCoupon(),
            $this->getPlace(),
        );
    }

    public function isFreeDelivery(): bool
    {
        return OrderPriceCalculator::isFreeDelivery(
            $this->totalItemsPriceWithoutDiscount(),
            $this->getPlace(),
        );
    }

    public function getDeliveryPrice(): int
    {
        return OrderPriceCalculator::getDeliveryPrice(
            $this->totalItemsPriceWithoutDiscount(),
            $this->getPlace(),
        );
    }

    public function getPackingPrice(): int
    {
        return OrderPriceCalculator::getPackingPrice();
    }

    public function getOrderData(): null|OrderFormData
    {
        return $this->storage->getOrderData();
    }

    public function getLockedWeek(): null|Week
    {
        return $this->storage->getLockedWeek();
    }

    public function getWeek(): Week
    {
        return $this->storage->getWeek();
    }

    public function containsTurkey(): bool
    {
        foreach ($this->getItems() as $item) {
            if ($item->product->isTurkey === true) {
                return true;
            }
        }

        return false;
    }

    public function containsNonTurkey(): bool
    {
        foreach ($this->getItems() as $item) {
            if ($item->product->isTurkey === false) {
                return true;
            }
        }

        return false;
    }

    public function getDeliveryPlace(): null|int
    {
        return $this->cartPlace->delivery()?->id;
    }

    public function removeItem(int $keyToRemove): void
    {
        $this->storage->removeItem($keyToRemove);

        if ($this->containsTurkey() === false) {
            $this->storage->storeLockedWeek(null, null);
        }
    }

    public function isOrderReadyToBePlaced(): bool
    {
        if ($this->getPlace() === null) {
            return false;
        }

        if ($this->getDate() === null) {
            return false;
        }

        if ($this->getOrderData() === null) {
            return false;
        }

        if ($this->itemsCount() === 0) {
            return false;
        }

        if ($this->isMinimalPriceMet() === false) {
            return false;
        }

        return true;
    }

    /**
     * Returns true if anything was removed from the cart
     */
    public function removeUnavailableTurkeysAtWeek(int $week, int $year): bool
    {
        $lockedWeek = $this->getLockedWeek();

        if ($lockedWeek === null || $this->containsTurkey() === false) {
            return false;
        }

        $calendar = $this->getColdProductsCalendar->all();
        $removedAnything = false;

        // Can not use foreach directly, because keys gets always recalculated, so needs to be wrapped in a while loop
        for($i = 0; $i <= count($this->getItems()); $i++) {
            foreach ($this->getItems() as $key => $item) {
                // Check weight, if not matched, remove it
                if ($item->product->isTurkey === true) {
                    $originalWeightFrom = $calendar[$lockedWeek->year][$lockedWeek->number][$item->product->turkeyType ?? 0]->weightFrom ?? null;
                    $originalWeightTo = $calendar[$lockedWeek->year][$lockedWeek->number][$item->product->turkeyType ?? 0]->weightTo ?? null;
                    $newWeightFrom = $calendar[$year][$week][$item->product->turkeyType ?? 0]->weightFrom ?? null;
                    $newWeightTo = $calendar[$year][$week][$item->product->turkeyType ?? 0]->weightTo ?? null;

                    if ($originalWeightFrom !== $newWeightFrom || $originalWeightTo !== $newWeightTo) {
                        $this->storage->removeItem($key);
                        $removedAnything = true;
                        break;
                    }
                }
            }
        }

        return $removedAnything;
    }

    /**
     * @param bool $alreadyChosen the days of the postal code were checked when the customer chose the date, so an outage of
     *                            Boxxi does not take it away
     *
     * @throws CoolBalikUnavailable only for a date which is not chosen yet
     */
    public function isDateAvailable(DateTimeImmutable $date, int $placeId, bool $alreadyChosen = false): bool
    {
        $date = $date->setTime(0, 0, 0);
        $place = $this->getPlaces->oneById($placeId);

        if ($place === null) {
            return false;
        }

        $today = (new DateTimeImmutable())->setTime(0, 0, 0);

        if ($date < $today) {
            return false;
        }

        $lockedWeek = $this->getLockedWeek();

        // Date is not available if cart contains cold turkey products and the weights does not match for locked and target week
        if ($lockedWeek !== null && $this->containsTurkey() === true) {
            $calendar = $this->getColdProductsCalendar->all();
            $year = (int) $date->format('Y');
            $week = (int) $date->format('W');

            foreach ($this->getItems() as $item) {
                // Check weight, if not matched, remove it
                if ($item->product->isTurkey === true) {
                    $originalWeightFrom = $calendar[$lockedWeek->year][$lockedWeek->number][$item->product->turkeyType ?? 0]->weightFrom ?? null;
                    $originalWeightTo = $calendar[$lockedWeek->year][$lockedWeek->number][$item->product->turkeyType ?? 0]->weightTo ?? null;
                    $newWeightFrom = $calendar[$year][$week][$item->product->turkeyType ?? 0]->weightFrom ?? null;
                    $newWeightTo = $calendar[$year][$week][$item->product->turkeyType ?? 0]->weightTo ?? null;

                    if ($originalWeightFrom !== $newWeightFrom || $originalWeightTo !== $newWeightTo) {
                        return false;
                    }
                }
            }
        }

        $weekDay = (int) $date->format('w'); // 0 = neděle, 1 = pondělí, ..., 6 = sobota
        $weekDay = $weekDay === 0 ? 7 : $weekDay; // Převedeme neděli na 7

        $allowDaysBefore = [
            1 => $place->day1AllowedDaysBefore,
            2 => $place->day2AllowedDaysBefore,
            3 => $place->day3AllowedDaysBefore,
            4 => $place->day4AllowedDaysBefore,
            5 => $place->day5AllowedDaysBefore,
            6 => $place->day6AllowedDaysBefore,
            7 => $place->day7AllowedDaysBefore,
        ];

        // "Otevřeno navíc": a date exception opens a weekday the place normally does not serve
        $extraOpenDaysBefore = $this->getPlaceClosedDays->openForPlace($placeId)[$date->format('Y-m-d')] ?? null;

        if ($extraOpenDaysBefore !== null && $allowDaysBefore[$weekDay] === null) {
            $allowDaysBefore[$weekDay] = $extraOpenDaysBefore;
        }

        $postalCode = $this->getDeliveryAddress()?->postalCode;

        if ($postalCode !== null && $placeId === $this->ceskaKrutaDelivery::DELIVERY_PLACE_ID) {
            $allowedDays = $this->ceskaKrutaDelivery->getAllowedDaysForPostalCode($postalCode);

            // Set to null days that we do not deliver to the address
            foreach ($allowDaysBefore as $allowedDay => $daysBefore) {
                if (!in_array($allowedDay, $allowedDays, true)) {
                    $allowDaysBefore[$allowedDay] = null;
                }
            }
        }

        if ($postalCode !== null && $placeId === $this->coolBalikDelivery::DELIVERY_PLACE_ID) {
            try {
                $allowedDays = $this->coolBalikDelivery->getAllowedDaysForPostalCode($postalCode);
            } catch (CoolBalikUnavailable $exception) {
                $allowedDays = $alreadyChosen ? range(1, 7) : throw $exception;
            }

            // Set to null days that we do not deliver to the address
            foreach ($allowDaysBefore as $allowedDay => $daysBefore) {
                if (!in_array($allowedDay, $allowedDays, true)) {
                    $allowDaysBefore[$allowedDay] = null;
                }
            }
        }

        $daysBefore = $allowDaysBefore[$weekDay];

        if ($daysBefore === null) {
            return false;
        }

        $skipDates = $this->getPlaceClosedDays->forPlace($placeId);

        if (in_array($date->format('Y-m-d'), $skipDates, true)) {
            return false;
        }

        // Zkontrolujeme, zda je datum dostatečně daleko od dnešního dne
        return $date->diff($today)->days >= $daysBefore;
    }
}
