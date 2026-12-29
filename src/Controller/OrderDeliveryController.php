<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Exceptions\PlaceNotAvailable;
use CeskaKruta\Web\Message\ChoosePickupPlace;
use CeskaKruta\Web\Services\OfferedPlaces;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

final class OrderDeliveryController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $bus,
        readonly private OfferedPlaces $offeredPlaces,
    ) {
    }

    #[Route(path: '/objednavka/zpusob-doruceni', name: 'order_delivery')]
    #[Route(path: '/objednavka/vybrat-misto-odberu/{placeId}', name: 'choose_order_pickup_place')]
    public function __invoke(Request $request, null|int $placeId = null): Response
    {
        if ($placeId !== null) {
            try {
                $this->bus->dispatch(
                    new ChoosePickupPlace($placeId),
                );
            } catch (HandlerFailedException $handlerFailedException) {
                if (!$handlerFailedException->getPrevious() instanceof PlaceNotAvailable) {
                    throw $handlerFailedException;
                }

                $this->addFlash('warning', PlaceNotAvailable::MESSAGE_FOR_CUSTOMER);

                return $this->redirectToRoute('order_delivery');
            }

            return $this->redirectToRoute('order_available_dates');
        }

        return $this->render('order_delivery.html.twig', [
            'places' => $this->offeredPlaces->forPickup(),
        ]);
    }
}
