<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Message\RepeatOrder;
use CeskaKruta\Web\Services\Cart\CartService;
use CeskaKruta\Web\Services\Security\SentForm;
use CeskaKruta\Web\Value\User;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class RepeatOrderController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        private readonly CartService $cartService,
        private readonly SentForm $sentForm,
    ) {
    }

    #[Route(path: '/uzivatel/objednavky/{orderId}/zopakovat', name: 'user_repeat_order')]
    public function __invoke(#[CurrentUser] User $loggedUser, int $orderId, Request $request): Response
    {
        if (!$this->sentForm->isValid($request)) {
            return $this->redirectToRoute('user_my_orders');
        }

        try {
            $this->bus->dispatch(
                new RepeatOrder(
                    $loggedUser->id,
                    $orderId,
                ),
            );

            $this->addFlash('success', 'Objednávka byla úspěšně zkopírována do košíku.');

            if ($this->cartService->getPlace() === null) {
                $this->addFlash('warning', 'Způsob doručení z této objednávky teď nemůžeme použít, vyberte si prosím nový.');
            }
        } catch (\Exception $e) {
            $this->logger->error('Failed to repeat order', ['exception' => $e, 'orderId' => $orderId, 'userId' => $loggedUser->id]);

            $this->addFlash('danger', 'Při kopírování objednávky došlo k chybě.');
        }

        return $this->redirectToRoute('cart');
    }
}
