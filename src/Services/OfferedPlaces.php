<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use CeskaKruta\Web\Exceptions\CoolBalikUnavailable;
use CeskaKruta\Web\Query\GetPlaces;
use CeskaKruta\Web\Value\Place;
use CeskaKruta\Web\Value\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Places the current customer can choose. Only active ones, the admin can deactivate a place at any time.
 */
readonly final class OfferedPlaces
{
    public function __construct(
        private GetPlaces $getPlaces,
        private CeskaKrutaDelivery $ceskaKrutaDelivery,
        private CoolBalikDelivery $coolBalikDelivery,
        private Security $security,
    ) {
    }

    /**
     * @return array<int, Place>
     */
    public function forPickup(): array
    {
        $user = $this->security->getUser();
        $isWholesale = $user instanceof User && $user->wholesaleAllowed;

        return array_filter(
            $this->getPlaces->all(),
            static fn (Place $place): bool => !$place->isDelivery && (!$place->allowOnlyWholesale || $isWholesale),
        );
    }

    /**
     * @return null|int id of the delivery that serves the address
     *
     * @throws CoolBalikUnavailable
     */
    public function deliveryForPostalCode(string $postalCode): null|int
    {
        $places = $this->getPlaces->all();

        return match (true) {
            isset($places[CeskaKrutaDelivery::DELIVERY_PLACE_ID]) && $this->ceskaKrutaDelivery->canDeliverToPostalCode($postalCode) => CeskaKrutaDelivery::DELIVERY_PLACE_ID,
            isset($places[CoolBalikDelivery::DELIVERY_PLACE_ID]) && $this->coolBalikDelivery->canDeliverToPostalCode($postalCode) => CoolBalikDelivery::DELIVERY_PLACE_ID,
            default => null,
        };
    }
}
