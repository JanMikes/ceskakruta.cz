<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller\Admin\Order;

use CeskaKruta\Web\Exceptions\PohodaRefusedDocument;
use CeskaKruta\Web\Exceptions\PohodaUnreachable;
use CeskaKruta\Web\Message\Admin\Order\SendOrderToPohoda;
use CeskaKruta\Web\Services\Admin\OrderListTarget;
use CeskaKruta\Web\Value\Admin\PohodaSyncResult;
use CeskaKruta\Web\Value\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * "Označené poslat do Pohody": every order is sent on its own (own transaction), a failure does not stop the rest.
 * Only when Pohoda does not answer several times in a row, the rest is not tried: every attempt waits for the timeout.
 */
final class OrdersPohodaBulkController extends AbstractController
{
    use HandleTrait;

    private const int GIVE_UP_AFTER = 2;

    public function __construct(
        MessageBusInterface $messageBus,
    ) {
        $this->messageBus = $messageBus;
    }

    #[Route(path: '/admin/objednavky/pohoda', name: 'admin_orders_pohoda_bulk', methods: ['POST'])]
    public function __invoke(#[CurrentUser] User $admin, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin-action', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $orderIds = array_values(array_unique(array_map('intval', array_filter(
            $request->request->all('orders'),
            static fn (mixed $id): bool => is_numeric($id),
        ))));

        $sent = 0;
        $failed = [];
        $alreadyThere = [];
        $refused = [];
        $unanswered = 0;

        foreach ($orderIds as $orderId) {
            if ($unanswered >= self::GIVE_UP_AFTER) {
                $failed[] = $orderId;

                continue;
            }

            try {
                if ($this->handle(new SendOrderToPohoda($orderId, $admin->id)) === PohodaSyncResult::AlreadyThere) {
                    $alreadyThere[] = $orderId;
                } else {
                    $sent++;
                }

                $unanswered = 0;
            } catch (HandlerFailedException $handlerFailedException) {
                $reason = $handlerFailedException->getPrevious();
                $unanswered = $reason instanceof PohodaUnreachable ? $unanswered + 1 : 0;

                if ($reason instanceof PohodaRefusedDocument) {
                    $refused[] = sprintf('%d: %s', $orderId, $reason->getMessage());
                } else {
                    $failed[] = $orderId;
                }
            }
        }

        if ($sent > 0 || ($failed === [] && $refused === [] && $alreadyThere === [])) {
            $this->addFlash('success', sprintf('Propsáno do Pohody: %d objednávek', $sent));
        }

        if ($alreadyThere !== []) {
            $this->addFlash('warning', 'V Pohodě už byly a nezměnily se objednávky: ' . implode(', ', $alreadyThere) . '. Pokud jste je mezitím upravili, opravte je i tam.');
        }

        if ($refused !== []) {
            $this->addFlash('danger', 'Pohoda odmítla objednávky: ' . implode('; ', $refused));
        }

        if ($failed !== []) {
            $this->addFlash('danger', 'Nepodařilo se propsat do Pohody objednávky: ' . implode(', ', $failed) . ($unanswered >= self::GIVE_UP_AFTER ? '. Pohoda neodpovídá.' : ''));
        }

        return $this->redirect(OrderListTarget::fromRequest($request));
    }
}
