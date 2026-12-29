<?php
declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Exceptions\InvalidResetPasswordToken;
use CeskaKruta\Web\Exceptions\UserNotRegistered;
use CeskaKruta\Web\FormData\ChangePasswordFormData;
use CeskaKruta\Web\FormType\ChangePasswordFormType;
use CeskaKruta\Web\Message\ResetPassword;
use CeskaKruta\Web\Services\PasswordResetTokenService;
use CeskaKruta\Web\Services\UserService;
use CeskaKruta\Web\Value\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ResetPasswordController extends AbstractController
{
    // Hash of the token from the link, set by OpenPasswordResetLinkController
    public const string SESSION_KEY = 'password_reset_token_hash';

    public function __construct(
        readonly private MessageBusInterface $bus,
        readonly private PasswordResetTokenService $passwordResetTokenService,
        readonly private UserService $userService,
    ) {}

    #[Route(path: '/obnoveni-hesla', name: 'reset_password_form')]
    public function __invoke(#[CurrentUser] null|User $user, Request $request): Response
    {
        if ($user !== null) {
            return $this->redirectToRoute('user_my_account');
        }

        $session = $request->getSession();
        $tokenHash = $session->get(self::SESSION_KEY);

        try {
            if (!is_string($tokenHash)) {
                throw new InvalidResetPasswordToken();
            }

            $email = $this->userService->getEmailById($this->passwordResetTokenService->getUserId($tokenHash));
        } catch (InvalidResetPasswordToken | UserNotRegistered) {
            return $this->refuseLink($session);
        }

        $formData = new ChangePasswordFormData();
        $form = $this->createForm(ChangePasswordFormType::class, $formData, [
            'min_length' => $this->userService->minPasswordLength($email),
        ]);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->bus->dispatch(
                    new ResetPassword($tokenHash, $formData->password),
                );

                $session->remove(self::SESSION_KEY);

                return $this->redirectToRoute('user_my_account');
            } catch (HandlerFailedException $failedException) {
                $realException = $failedException->getPrevious();

                if ($realException instanceof InvalidResetPasswordToken) {
                    return $this->refuseLink($session);
                }

                throw $realException ?? $failedException;
            }
        }

        return $this->render('reset_password.html.twig', [
            'form' => $form,
        ]);
    }

    private function refuseLink(SessionInterface $session): Response
    {
        $session->remove(self::SESSION_KEY);
        $this->addFlash('danger', 'Neplatný odkaz pro obnovu hesla, zkuste prosím obnovit znovu.');

        return $this->redirectToRoute('forgotten_password');
    }
}
