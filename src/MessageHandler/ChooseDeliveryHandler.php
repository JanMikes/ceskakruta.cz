<?php

declare(strict_types=1);

namespace CeskaKruta\Web\MessageHandler;

use CeskaKruta\Web\Exceptions\CoolBalikUnavailable;
use CeskaKruta\Web\Exceptions\UnsupportedDeliveryToPostalCode;
use CeskaKruta\Web\Message\ChooseDelivery;
use CeskaKruta\Web\Services\Cart\CartStorage;
use CeskaKruta\Web\Services\OfferedPlaces;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChooseDeliveryHandler
{
    public function __construct(
        private CartStorage $cartStorage,
        private OfferedPlaces $offeredPlaces,
    ) {
    }

    /**
     * @throws CoolBalikUnavailable
     * @throws UnsupportedDeliveryToPostalCode
     */
    public function __invoke(ChooseDelivery $message): void
    {
        $postalCode = $message->address->postalCode;

        // Before the cart is changed: during an outage of Boxxi it must not keep the previous place with an unchecked address
        $deliveryPlace = $this->offeredPlaces->deliveryForPostalCode($postalCode);

        $this->cartStorage->storePickupPlace(null);
        $this->cartStorage->storeDeliveryAddress($message->address);
        $this->cartStorage->storeDeliveryPlace($deliveryPlace);

        if ($deliveryPlace === null) {
            throw new UnsupportedDeliveryToPostalCode();
        }
    }
}
