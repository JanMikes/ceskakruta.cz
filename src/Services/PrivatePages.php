<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Pages with passwords and with data of a customer: no scripts of other companies, their address is not sent to other sites.
 */
final class PrivatePages
{
    /** Regular expression for PHP and JavaScript, matches the path */
    public const string PATTERN = '^/(uzivatel|prihlaseni|registrace|zapomenute-heslo|obnoveni-hesla)(/|$)';

    public static function isPrivate(string $path): bool
    {
        return preg_match('~' . self::PATTERN . '~D', $path) === 1;
    }

    // After the listeners that set headers of all pages
    #[AsEventListener(priority: -100)]
    public function setReferrerPolicy(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && self::isPrivate($event->getRequest()->getPathInfo())) {
            $event->getResponse()->headers->set('Referrer-Policy', 'same-origin');
        }
    }
}
