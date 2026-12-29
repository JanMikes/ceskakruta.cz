<?php

declare(strict_types=1);

namespace CeskaKruta\Web\ConsoleCommands;

use CeskaKruta\Web\Message\ProcessDueRecurringOrders;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrdersRun;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand('app:recurring-orders:process', 'Creates orders from the recurring ones after their ordering deadline (cron)')]
final class ProcessRecurringOrdersConsoleCommand extends Command
{
    use HandleTrait;

    public function __construct(#[Target('batch_bus')] MessageBusInterface $batchBus)
    {
        $this->messageBus = $batchBus;

        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $run = $this->handle(new ProcessDueRecurringOrders());
        assert($run instanceof RecurringOrdersRun);

        if ($run->anotherRunInProgress) {
            $output->writeln('Another run is in progress, nothing done.');

            return Command::SUCCESS;
        }

        foreach ($run->skipped as $id => $problem) {
            $output->writeln(sprintf('skipped %s: %s', $id, $problem->value));
        }

        foreach (['created' => $run->created, 'mail not sent' => $run->createdWithoutMail, 'failed' => $run->failed] as $label => $ids) {
            foreach ($ids as $id) {
                $output->writeln($label . ' ' . $id);
            }
        }

        $output->writeln(sprintf('Recurring orders: %d created, %d failed, %d skipped.', count($run->created), count($run->failed), count($run->skipped)));

        return $run->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
    }
}
