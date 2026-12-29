<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PostgreSQL refuses values that MariaDB took silently, every query with them would end as an error 500. No browser sends
 * them, only bots: text that is not UTF-8 or has a NUL byte → 400, a number in the URL that no `integer` id can have → 404.
 */
final class RejectUnstorableInputListener
{
    private const MAX_INTEGER = 2_147_483_647;

    // Before the router and the firewall (the login form reads the e-mail there)
    #[AsEventListener(priority: 512)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $values = [rawurldecode($request->getPathInfo()), $request->query->all(), $request->request->all()];

        array_walk_recursive($values, static function (mixed $value): void {
            if (is_string($value) && (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8'))) {
                throw new BadRequestHttpException('The request contains invalid characters.');
            }
        });
    }

    #[AsEventListener]
    public function onControllerArguments(ControllerArgumentsEvent $event): void
    {
        foreach ($event->getArguments() as $argument) {
            if (is_int($argument) && abs($argument) > self::MAX_INTEGER) {
                throw new NotFoundHttpException();
            }
        }
    }
}
