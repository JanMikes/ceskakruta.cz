<?php
declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Exceptions\PlaceNotAvailable;
use CeskaKruta\Web\Services\Cart\CartService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class OrderContactInfoController extends AbstractController
{
    public function __construct(
        private readonly CartService $cartService,
    ) {
    }

    #[Route(path: '/objednavka/kontaktni-udaje', name: 'order_contact_info')]
    public function __invoke(): Response
    {
        if ($this->cartService->isChosenPlaceLost()) {
            $this->addFlash('warning', PlaceNotAvailable::MESSAGE_FOR_CUSTOMER);

            return $this->redirectToRoute('order_delivery');
        }

        return $this->render('order_contact_info.html.twig');
    }
}
