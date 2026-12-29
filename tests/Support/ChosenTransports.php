<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * Remembers the transport that each mail of the current kernel (= the last request) asked for. The header X-Transport is removed on
 * sending.
 */
final class ChosenTransports implements TransportInterface
{
    /** @var list<null|string> */
    public static array $names = [];

    public function __construct(
        public readonly Transports $inner,
    ) {
        self::$names = [];
    }

    public function send(RawMessage $message, null|Envelope $envelope = null): null|SentMessage
    {
        self::$names[] = $message instanceof Message ? $message->getHeaders()->get('X-Transport')?->getBodyAsString() : null;

        return $this->inner->send($message, $envelope);
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }
}
