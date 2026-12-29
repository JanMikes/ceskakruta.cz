<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * For buttons that change something without a Symfony form, the token is in `_action_token.html.twig`.
 */
readonly final class SentForm
{
    public function __construct(
        private CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    /**
     * False = do nothing and redirect to the page with the button. An opened address (old links) needs no message.
     */
    public function isValid(Request $request): bool
    {
        if (!$request->isMethod(Request::METHOD_POST)) {
            return false;
        }

        $token = $request->request->all()['_token'] ?? null;

        if (is_string($token) && $this->csrfTokenManager->isTokenValid(new CsrfToken('submit', $token))) {
            return true;
        }

        $session = $request->getSession();
        assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add('danger', 'Akci se nepodařilo dokončit, zkuste to prosím znovu.');

        return false;
    }
}
