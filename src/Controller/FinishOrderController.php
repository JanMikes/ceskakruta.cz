<?php
declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Exceptions\CouponExpired;
use CeskaKruta\Web\Exceptions\CouponOrderDateExceeded;
use CeskaKruta\Web\Exceptions\CouponUsageLimitReached;
use CeskaKruta\Web\Message\CreateOrder;
use CeskaKruta\Web\Services\Cart\CartService;
use CeskaKruta\Web\Value\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class FinishOrderController extends AbstractController
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[Route(path: '/objednat', name: 'finish_order')]
    public function __invoke(#[CurrentUser] null|User $user): Response
    {
        // What the customer confirmed is not what would be ordered, the recapitulation explains it
        if ($this->cartService->isChosenPlaceLost() || $this->cartService->areUnavailableItemsRemoved()) {
            return $this->redirectToRoute('order_recapitulation');
        }

        if ($this->cartService->isOrderReadyToBePlaced() === false) {
            return $this->redirectToRoute('cart');
        }

        try {
            $this->bus->dispatch(
                new CreateOrder($user?->id), // TODO: pass arguments here
            );
        } catch (HandlerFailedException $handlerFailedException) {
            $previousException = $handlerFailedException->getPrevious();

            if ($previousException instanceof CouponExpired || $previousException instanceof CouponOrderDateExceeded || $previousException instanceof CouponUsageLimitReached) {
                // It checks the coupon as well and explains what is wrong
                return $this->redirectToRoute('order_recapitulation');
            }

            throw $handlerFailedException;
        }

        return $this->redirectToRoute('thank_you_for_order');
    }
}
