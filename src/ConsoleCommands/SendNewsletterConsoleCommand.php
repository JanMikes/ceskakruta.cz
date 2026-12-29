<?php

declare(strict_types=1);

namespace CeskaKruta\Web\ConsoleCommands;

use CeskaKruta\Web\Message\Admin\Newsletter\SendNewsletterBatch;
use CeskaKruta\Web\Value\Admin\NewsletterBatchResult;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand('app:newsletter:send', 'Queues and sends the next batch of the newsletter (cron)')]
final class SendNewsletterConsoleCommand extends Command
{
    use HandleTrait;

    public function __construct(MessageBusInterface $messageBus)
    {
        $this->messageBus = $messageBus;

        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->handle(new SendNewsletterBatch());
        assert($result instanceof NewsletterBatchResult);

        if ($result->disabled) {
            $output->writeln('Newsletter is switched off (NEWSLETTER_ENABLED), nothing queued, nothing sent.');

            return Command::SUCCESS;
        }

        $output->writeln(sprintf('Newsletter: %d queued, %d sent.', $result->queued, count($result->sent)));

        if ($result->error !== null) {
            $output->writeln('Failed: ' . $result->error);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
