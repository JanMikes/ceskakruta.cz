<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Security;

use CeskaKruta\Web\Value\PasswordLength;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Asks an admin with an older, shorter password to change it. The length is known only while signing in: nothing about
 * it is stored, the message is shown once after every sign-in.
 */
final class ShortAdminPasswordWarning implements EventSubscriberInterface
{
    // The admin layout adds a link to the form
    public const string FLASH = 'short_password';

    public static function getSubscribedEvents(): array
    {
        return [LoginSuccessEvent::class => 'onLogin'];
    }

    public function onLogin(LoginSuccessEvent $event): void
    {
        // The credentials are missing when the user was remembered
        if ($event->getFirewallName() !== 'admin' || !$event->getPassport()->hasBadge(PasswordCredentials::class)) {
            return;
        }

        // The credentials forget the password after the check, so it is counted in the form
        $length = mb_strlen($event->getRequest()->request->getString('_password'));
        $session = $event->getRequest()->getSession();

        if ($length < PasswordLength::MIN_ADMIN && $session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->set(self::FLASH, sprintf('Vaše heslo je kratší než %d znaků. Nastavte si prosím delší.', PasswordLength::MIN_ADMIN));
        }
    }
}
