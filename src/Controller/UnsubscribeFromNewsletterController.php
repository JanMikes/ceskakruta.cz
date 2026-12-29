<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Services\NewsletterSubscriptionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class UnsubscribeFromNewsletterController extends AbstractController
{
    public function __construct(
        readonly private NewsletterSubscriptionService $newsletterSubscriptionService,
    ) {}

    #[Route(path: '/odhlasit-newsletter/{email}/{hash}', name: 'unsubscribe_newsletter')]
    public function __invoke(string $email, string $hash, Request $request): Response
    {
        if (!$this->newsletterSubscriptionService->isUnsubscribeHashValid($email, $hash)) {
            $this->addFlash('danger', 'Omlouváme se, odkaz pro odhlášení z odběru novinek není platný. Napište nám prosím na <a href="mailto:info@ceskakruta.cz">info@ceskakruta.cz</a> a odhlásíme vás.');

            return $this->redirectToRoute('homepage');
        }

        // Mail programs and antiviruses open the links by themselves. The hash is the authorization, no other token is needed.
        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('unsubscribe_newsletter.html.twig', ['email' => $email]);
        }

        // The answer is the same for an address that is not subscribed
        $this->newsletterSubscriptionService->unsubscribe($email);
        $this->addFlash('success', 'Hotovo, na tuto adresu už novinky posílat nebudeme.');

        return $this->redirectToRoute('homepage');
    }
}
