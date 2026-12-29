<?php

declare(strict_types=1);

namespace CeskaKruta\Web\MessageHandler;

use CeskaKruta\Web\Exceptions\UserAlreadyRegistered;
use CeskaKruta\Web\Exceptions\UserNotRegistered;
use CeskaKruta\Web\Message\RegisterUser;
use CeskaKruta\Web\Services\AdvisoryLock;
use CeskaKruta\Web\Services\Security\SignIn;
use CeskaKruta\Web\Services\Security\UserProvider;
use CeskaKruta\Web\Services\UserService;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RegisterUserHandler
{
    public function __construct(
        private UserProvider $userProvider,
        private UserService $userService,
        private SignIn $signIn,
        private MailerInterface $mailer,
        private AdvisoryLock $lock,
    ) {
    }

    /**
     * @throws UserAlreadyRegistered
     */
    public function __invoke(RegisterUser $message): void
    {
        // The column is not unique: two registrations at the same time would both find the e-mail free
        $this->lock->acquireForTransaction('registration ' . mb_strtolower($message->email));

        try {
            $this->userProvider->loadUserByIdentifier($message->email);

            throw new UserAlreadyRegistered();
        } catch (UserNotRegistered) {
            $this->userService->register($message);

            // Manually log in the user
            $user = $this->userProvider->loadUserByIdentifier($message->email);
            ($this->signIn)($user, 'main');

            $email = (new TemplatedEmail())
                ->from('info@ceskakruta.cz')
                ->to($message->email)
                ->subject('Potvrzení registrace účtu na ceskakruta.cz')
                ->htmlTemplate('emails/registration.html.twig')
                ->context([
                    'user' => $user,
                ]);

            $this->mailer->send($email);
        }
    }
}
