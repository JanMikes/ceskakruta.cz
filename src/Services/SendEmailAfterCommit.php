<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use CeskaKruta\Web\Value\AfterCommitEmail;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsEventListener]
readonly final class SendEmailAfterCommit
{
    public function __invoke(MessageEvent $event): void
    {
        if ($event->isQueued() && $event->getMessage() instanceof AfterCommitEmail) {
            $event->addStamp(new DispatchAfterCurrentBusStamp());
        }
    }
}
