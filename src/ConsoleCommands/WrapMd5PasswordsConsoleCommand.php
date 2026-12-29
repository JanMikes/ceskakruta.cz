<?php

declare(strict_types=1);

namespace CeskaKruta\Web\ConsoleCommands;

use CeskaKruta\Web\Message\WrapMd5Passwords;
use CeskaKruta\Web\Query\GetPasswordFormats;
use CeskaKruta\Web\Services\Security\PasswordHasher;
use CeskaKruta\Web\Value\WrappedPasswordsBatch;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every batch is one transaction: the command can be interrupted and started again at any time.
 */
#[AsCommand('app:passwords:wrap-md5', 'Wraps the remaining MD5 passwords in bcrypt, nobody has to do anything (run by hand, once)')]
final class WrapMd5PasswordsConsoleCommand extends Command
{
    use HandleTrait;

    public function __construct(
        MessageBusInterface $messageBus,
        private readonly GetPasswordFormats $getPasswordFormats,
        private readonly PasswordHasher $passwordHasher,
    ) {
        $this->messageBus = $messageBus;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only prints the counts and the expected duration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $todo = $this->printFormats($output);

        if ($input->getOption('dry-run') === true) {
            $start = hrtime(true);
            $this->passwordHasher->takeTimeOfVerification();
            $seconds = (hrtime(true) - $start) / 1e9;
            $output->writeln(sprintf('Dry run, nothing changed. One password takes %d ms, all of them about %d s.', round($seconds * 1000), ceil($seconds * $todo)));

            return Command::SUCCESS;
        }

        $wrapped = $changedMeanwhile = $lastId = 0;
        do {
            $batch = $this->handle(new WrapMd5Passwords($lastId));
            assert($batch instanceof WrappedPasswordsBatch);

            $wrapped += $batch->wrapped;
            $changedMeanwhile += $batch->changedMeanwhile;
            $lastId = $batch->lastId;

            if ($lastId !== null) {
                $output->writeln(sprintf('%d of %d', $wrapped + $changedMeanwhile, $todo));
            }
        } while ($lastId !== null);

        $output->writeln(sprintf('Done: %d wrapped, %d changed by their owners meanwhile.', $wrapped, $changedMeanwhile));
        $this->printFormats($output);

        return Command::SUCCESS;
    }

    private function printFormats(OutputInterface $output): int
    {
        $formats = $this->getPasswordFormats->count();
        $output->writeln(sprintf('Passwords: %d MD5, %d wrapped MD5, %d bcrypt, %d other.', $formats->md5, $formats->wrappedMd5, $formats->bcrypt, $formats->other));

        return $formats->md5;
    }
}
