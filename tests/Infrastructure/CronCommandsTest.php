<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\ConsoleCommands\ProcessRecurringOrdersConsoleCommand;
use CeskaKruta\Web\ConsoleCommands\SendNewsletterConsoleCommand;
use CeskaKruta\Web\Message\Admin\Newsletter\SendNewsletterBatch;
use CeskaKruta\Web\Message\ProcessDueRecurringOrders;
use CeskaKruta\Web\Tests\Support\IntegrationTestCase;
use CeskaKruta\Web\Value\Admin\NewsletterBatchResult;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrderProblem;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrdersRun;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The commands only dispatch a message and print its result; what the handlers do is in the tests of recurring orders and
 * of the newsletter. The exit code is what the alert of the cron looks at.
 */
final class CronCommandsTest extends IntegrationTestCase
{
    #[DataProvider('recurringOrders')]
    public function testRecurringOrders(RecurringOrdersRun $run, int $exitCode, string $output): void
    {
        $bus = $this->busReturning($run, ProcessDueRecurringOrders::class);

        $this->assertCommand(new ProcessRecurringOrdersConsoleCommand($bus), $exitCode, $output);
    }

    /**
     * @return iterable<string, array{RecurringOrdersRun, int, string}>
     */
    public static function recurringOrders(): iterable
    {
        yield 'nothing due' => [new RecurringOrdersRun(), 0, "Recurring orders: 0 created, 0 failed, 0 skipped.\n"];
        yield 'created and skipped' => [
            new RecurringOrdersRun(created: ['a'], skipped: ['b' => RecurringOrderProblem::NoPlace]),
            0,
            "skipped b: no_active_preferred_place\ncreated a\nRecurring orders: 1 created, 0 failed, 1 skipped.\n",
        ];
        yield 'failed' => [new RecurringOrdersRun(created: ['a'], failed: ['b']), 1, "created a\nfailed b\nRecurring orders: 1 created, 1 failed, 0 skipped.\n"];
        yield 'created without a mail' => [new RecurringOrdersRun(['a'], ['a']), 1, "created a\nmail not sent a\nRecurring orders: 1 created, 0 failed, 0 skipped.\n"];
        yield 'another run' => [new RecurringOrdersRun(anotherRunInProgress: true), 0, "Another run is in progress, nothing done.\n"];
    }

    #[DataProvider('newsletter')]
    public function testNewsletter(NewsletterBatchResult $result, int $exitCode, string $output): void
    {
        $bus = $this->busReturning($result, SendNewsletterBatch::class);

        $this->assertCommand(new SendNewsletterConsoleCommand($bus), $exitCode, $output);
    }

    /**
     * @return iterable<string, array{NewsletterBatchResult, int, string}>
     */
    public static function newsletter(): iterable
    {
        yield 'sent' => [new NewsletterBatchResult(3, [5, 6]), 0, "Newsletter: 3 queued, 2 sent.\n"];
        yield 'failed' => [new NewsletterBatchResult(3, [5], 'reason'), 1, "Newsletter: 3 queued, 1 sent.\nFailed: reason\n"];
        yield 'off' => [new NewsletterBatchResult(disabled: true), 0, "Newsletter is switched off (NEWSLETTER_ENABLED), nothing queued, nothing sent.\n"];
    }

    /**
     * Names used by the crontab, with the real buses and handlers.
     */
    #[DataProvider('names')]
    public function testCommandsAreRegistered(string $name, string $output): void
    {
        $this->connection()->executeStatement('UPDATE actuality_newsletter SET is_sent_flag = 1');
        $this->connection()->executeStatement('UPDATE newsletter SET del_flag = 1');

        self::assertNotNull(self::$kernel);
        $this->assertCommand((new Application(self::$kernel))->find($name), 0, $output);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function names(): iterable
    {
        yield ['app:recurring-orders:process', "Recurring orders: 0 created, 0 failed, 0 skipped.\n"];
        yield ['app:newsletter:send', "Newsletter: 0 queued, 0 sent.\n"];
    }

    private function assertCommand(Command $command, int $exitCode, string $output): void
    {
        $tester = new CommandTester($command);

        self::assertSame($exitCode, $tester->execute([]));
        self::assertSame($output, $tester->getDisplay(true));
    }

    /**
     * @param class-string $message
     */
    private function busReturning(object $result, string $message): MessageBusInterface
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf($message))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message, [new HandledStamp($result, 'handler')]));

        return $bus;
    }
}
