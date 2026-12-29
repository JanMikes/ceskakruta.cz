<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Services\PasswordResetTokenService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The mailed link: moves the token from the address to the session. Nothing is used up, the link can be opened repeatedly.
 */
final class OpenPasswordResetLinkController extends AbstractController
{
    #[Route(path: '/obnoveni-hesla/{token}', name: 'reset_password')]
    public function __invoke(Request $request, #[\SensitiveParameter] string $token): Response
    {
        $request->getSession()->set(ResetPasswordController::SESSION_KEY, PasswordResetTokenService::hash($token));

        return $this->redirectToRoute('reset_password_form');
    }
}
