<?php
declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Services\Cart\CartStorage;
use CeskaKruta\Web\Services\Security\SentForm;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class EmptyCartController extends AbstractController
{
    public function __construct(
        private readonly CartStorage $cartStorage,
        private readonly SentForm $sentForm,
    ) {
    }

    #[Route(path: '/vyprazdnit-kosik', name: 'empty_cart')]
    public function __invoke(Request $request): Response
    {
        if ($this->sentForm->isValid($request)) {
            $this->cartStorage->clearItems();
        }

        return $this->redirectToRoute('cart');
    }
}
