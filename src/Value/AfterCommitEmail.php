<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;

/**
 * E-mail sent only after the transaction of the message handler was committed (SendEmailAfterCommit), never when it was
 * rolled back. A failure of the sending is then a DelayedMessageHandlingException of the dispatch.
 */
final class AfterCommitEmail extends TemplatedEmail
{
}
