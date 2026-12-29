<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Message;

use Symfony\Component\Mime\Email;

readonly final class SendOrderEmails
{
    /**
     * @param non-empty-list<Email> $emails
     */
    public function __construct(
        public array $emails,
    ) {
    }
}
