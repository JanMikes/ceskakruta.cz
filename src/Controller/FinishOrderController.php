<?php
declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Exceptions\CouponExpired;
use CeskaKruta\Web\Exceptions\CouponOrderDateExceeded;
use CeskaKruta\Web\Exceptions\CouponUsageLimitReached;
use CeskaKruta\Web\Message\CreateOrder;
use CeskaKruta\Web\Services\Cart\CartService;
use CeskaKruta\Web\Services\Cart\CartStorage;
use CeskaKruta\Web\Services\FormLimits;
use CeskaKruta\Web\Services\Security\SentForm;
use CeskaKruta\Web\Value\User;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class FinishOrderController extends AbstractController
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly CartStorage $cartStorage,
        private readonly MessageBusInterface $bus,
        private readonly SentForm $sentForm,
        private readonly FormLimits $formLimits,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/objednat', name: 'finish_order')]
    public function __invoke(#[CurrentUser] null|User $user, Request $request): Response
    {
        if (!$this->sentForm->isValid($request)) {
            if ($this->cartService->isOrderReadyToBePlaced()) {
                $this->addFlash('warning', 'Objednávka ještě není odeslaná, potvrďte ji prosím tlačítkem Závazně objednat.');
            }

            return $this->redirectToRoute('order_recapitulation');
        }

        // What the customer confirmed is not what would be ordered, the recapitulation explains it
        if ($this->cartService->isChosenPlaceLost() || $this->cartService->areUnavailableItemsRemoved()) {
            return $this->redirectToRoute('order_recapitulation');
        }

        // Second click: it waited for the first one (lock of the session), which created the order and emptied the cart
        if ($this->cartStorage->getItems() === [] && $this->cartStorage->getLastOrderId() !== null) {
            return $this->redirectToRoute('thank_you_for_order');
        }

        if ($this->cartService->isOrderReadyToBePlaced() === false) {
            return $this->redirectToRoute('cart');
        }

        $refusal = $this->formLimits->refusal('order', $this->cartService->getOrderData()->email ?? '');

        if ($refusal !== null) {
            $this->addFlash('warning', $refusal);

            return $this->redirectToRoute('order_recapitulation');
        }

        try {
            $this->bus->dispatch(
                new CreateOrder($user?->id), // TODO: pass arguments here
            );
        } catch (DelayedMessageHandlingException $exception) {
            // The order is saved, only its mails were not sent. Without the message of the exception, it quotes addresses.
            $orderId = $this->cartStorage->getLastOrderId();
            $this->logger->error('Order {orderId} created, but its e-mail was not sent ({reason})', [
                'orderId' => $orderId,
                'reason' => implode(', ', array_unique(array_map(get_class(...), $exception->getWrappedExceptions(recursive: true)))),
            ]);
            $this->cartStorage->storeOrderWithoutEmail($orderId);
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
