<?php

declare(strict_types=1);

namespace CeskaKruta\Web\MessageHandler;

use CeskaKruta\Web\Message\SendOrderEmails;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The customer waits for it. When the mail server does not answer, the next mail would only wait for the same time again; when it
 * refuses one of the mails, the others are still sent.
 */
#[AsMessageHandler]
readonly final class SendOrderEmailsHandler
{
    public function __construct(
        private TransportInterface $transport,
    ) {
    }

    /**
     * @throws TransportExceptionInterface
     */
    public function __invoke(SendOrderEmails $message): void
    {
        $refusal = null;

        foreach ($message->emails as $email) {
            try {
                $this->transport->send($email);
            } catch (UnexpectedResponseException $exception) {
                $refusal ??= $exception;
            }
        }

        if ($refusal !== null) {
            throw $refusal;
        }
    }
}
