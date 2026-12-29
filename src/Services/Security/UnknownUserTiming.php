<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Security;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Signing in with an unknown e-mail takes as long as with a wrong password.
 */
final readonly class UnknownUserTiming implements EventSubscriberInterface
{
    public function __construct(
        private PasswordHasher $passwordHasher,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [LoginFailureEvent::class => 'onLoginFailure'];
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $exception = $event->getException();

        if ($exception instanceof UserNotFoundException || $exception->getPrevious() instanceof UserNotFoundException) {
            $this->passwordHasher->takeTimeOfVerification();
        }
    }
}
