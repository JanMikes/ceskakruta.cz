<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Cart;

use CeskaKruta\Web\Query\GetPlaces;
use CeskaKruta\Web\Services\CeskaKrutaDelivery;
use CeskaKruta\Web\Services\CoolBalikDelivery;
use CeskaKruta\Web\Services\OfferedPlaces;
use CeskaKruta\Web\Value\Place;

/**
 * Place chosen in the cart. The session lives for weeks, so a place that is not offered any more counts as none.
 */
readonly final class CartPlace
{
    public function __construct(
        private CartStorage $storage,
        private OfferedPlaces $offeredPlaces,
        private GetPlaces $getPlaces,
    ) {
    }

    public function pickup(): null|Place
    {
        $placeId = $this->storage->getPickupPlace();

        return $placeId !== null ? $this->offeredPlaces->forPickup()[$placeId] ?? null : null;
    }

    public function delivery(): null|Place
    {
        $placeId = $this->storage->getDeliveryPlace();

        if (
            !in_array($placeId, [CeskaKrutaDelivery::DELIVERY_PLACE_ID, CoolBalikDelivery::DELIVERY_PLACE_ID], true)
            || $this->storage->getDeliveryAddress() === null
        ) {
            return null;
        }

        return $this->getPlaces->oneById($placeId);
    }

    public function chosen(): null|Place
    {
        return $this->delivery() ?? $this->pickup();
    }

    /**
     * The customer chose a place, but it is not offered any more.
     */
    public function isLost(): bool
    {
        return $this->chosen() === null && ($this->storage->getDeliveryPlace() ?? $this->storage->getPickupPlace()) !== null;
    }
}
