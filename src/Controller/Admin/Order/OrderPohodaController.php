<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller\Admin\Order;

use CeskaKruta\Web\Exceptions\PohodaRefusedDocument;
use CeskaKruta\Web\Exceptions\PohodaUnreachable;
use CeskaKruta\Web\Exceptions\RecordNotFound;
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

final class OrderPohodaController extends AbstractController
{
    use HandleTrait;

    public function __construct(
        MessageBusInterface $messageBus,
    ) {
        $this->messageBus = $messageBus;
    }

    #[Route(path: '/admin/objednavky/{id}/pohoda', name: 'admin_order_pohoda', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function __invoke(#[CurrentUser] User $admin, Request $request, int $id): Response
    {
        if (!$this->isCsrfTokenValid('admin-action', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            if ($this->handle(new SendOrderToPohoda($id, $admin->id)) === PohodaSyncResult::AlreadyThere) {
                $this->addFlash('warning', sprintf('Objednávka %d už v Pohodě byla a Pohoda ji nezměnila. Pokud jste ji mezitím upravili, opravte ji i tam.', $id));
            } else {
                $this->addFlash('success', 'Objednávka propsána do Pohody');
            }
        } catch (HandlerFailedException $handlerFailedException) {
            $reason = $handlerFailedException->getPrevious();

            if ($reason instanceof RecordNotFound) {
                throw $this->createNotFoundException();
            }

            $this->addFlash('danger', match (true) {
                $reason instanceof PohodaRefusedDocument => sprintf('Pohoda objednávku %d odmítla: %s', $id, $reason->getMessage()),
                $reason instanceof PohodaUnreachable => sprintf('Objednávku %d se nepodařilo propsat, Pohoda neodpovídá.', $id),
                default => sprintf('Objednávku %d se nepodařilo propsat do Pohody.', $id),
            });
        }

        return $this->redirect(OrderListTarget::fromRequest($request) . '#item-' . $id);
    }
}
