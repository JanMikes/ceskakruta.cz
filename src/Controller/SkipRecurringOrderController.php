<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Exceptions\PlaceNotAvailable;
use CeskaKruta\Web\Message\SkipRecurringOrder;
use CeskaKruta\Web\Services\Security\SentForm;
use CeskaKruta\Web\Value\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SkipRecurringOrderController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $bus,
        private readonly SentForm $sentForm,
    ) {
    }

    #[Route(path: '/uzivatel/preskocit-pravidelnou-objednavku/{day}', name: 'user_skip_recurring_order')]
    public function __invoke(#[CurrentUser] User $loggedUser, int $day, Request $request): Response
    {
        if (!$this->sentForm->isValid($request)) {
            return $this->redirectToRoute('user_recurring_order', ['day' => $day]);
        }

        try {
            $this->bus->dispatch(
                new SkipRecurringOrder(userId: $loggedUser->id, dayOfWeek: $day),
            );
        } catch (HandlerFailedException $handlerFailedException) {
            if (!$handlerFailedException->getPrevious() instanceof PlaceNotAvailable) {
                throw $handlerFailedException;
            }

            // The page explains it
            return $this->redirectToRoute('user_recurring_order');
        }

        $this->addFlash('success', 'Příští pravidelná objednávka na tento den byla přeskočena.');

        return $this->redirectToRoute('user_recurring_order', ['day' => $day]);
    }
}