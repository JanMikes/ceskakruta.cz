<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\Newsletter;

use CeskaKruta\Web\Message\Admin\Newsletter\SendNewsletterBatch;
use CeskaKruta\Web\Value\Admin\NewsletterBatchResult;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Mime\Email;

/**
 * Arrange/act helpers for the newsletter cron (PLAN §2.5, §3.8), used by AdminWebTestCase subclasses.
 */
trait NewsletterCronHelpers
{
    /**
     * Isolates the queue from rows of other fixtures: every existing queue row is marked sent
     * and every existing subscriber is soft deleted (so "fill missing" only sees subscribers added by the test).
     */
    private function isolateNewsletterQueue(): void
    {
        $this->connection()->executeStatement('UPDATE actuality_newsletter SET is_sent_flag = 1');
        $this->connection()->executeStatement('UPDATE newsletter SET del_flag = 1');
    }

    /**
     * Inserts an actuality, it becomes the latest one (highest id) for the cron.
     */
    private function insertActuality(string $name, string $insDt = '2025-06-01 12:00:00', string $text = '<p>Text emailu</p>', string $textFull = '<p>Text webu</p>'): int
    {
        return $this->insert('actuality', [
            'date' => substr($insDt, 0, 10),
            'name' => $name,
            'text' => $text,
            'text_full' => $textFull,
            'ins_dt' => $insDt,
        ]);
    }

    private function insertSubscriber(string $email, string $insDt = '2025-01-01 10:00:00', int $active = 1, int $deleted = 0): int
    {
        return $this->insert('newsletter', [
            'email' => $email,
            'ins_dt' => $insDt,
            'active_flag' => $active,
            'del_flag' => $deleted,
        ]);
    }

    private function insertQueueRow(int $actualityId, string $email, int $sent = 0, int $active = 1, int $deleted = 0): int
    {
        return $this->insert('actuality_newsletter', [
            'actuality_id' => $actualityId,
            'email' => $email,
            'is_sent_flag' => $sent,
            'active_flag' => $active,
            'del_flag' => $deleted,
        ]);
    }

    /**
     * One run of the cron in a new kernel, as every run is a new process.
     */
    private function sendNewsletterBatch(): NewsletterBatchResult
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        $result = self::getContainer()->get(MessageBusInterface::class)->dispatch(new SendNewsletterBatch())->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(NewsletterBatchResult::class, $result);

        return $result;
    }

    /**
     * Run without a failure.
     *
     * @return array{queued: int, sent: list<int>}
     */
    private function runNewsletterCron(): array
    {
        $result = $this->sendNewsletterBatch();
        self::assertNull($result->error);
        self::assertFalse($result->disabled);

        return ['queued' => $result->queued, 'sent' => $result->sent];
    }

    /**
     * Emails actually handed to a transport during the last run (queued = before the messenger handler, skipped).
     *
     * @return list<Email>
     */
    private function sentNewsletterEmails(): array
    {
        $emails = [];

        foreach (self::getMailerEvents() as $event) {
            if ($event->isQueued()) {
                continue;
            }

            $message = $event->getMessage();
            self::assertInstanceOf(Email::class, $message);
            $emails[] = $message;
        }

        return $emails;
    }

    /**
     * Events dispatched by Mailer::send() before routing to a transport, the only place where X-Transport is still present
     * (Transports removes the header before the chosen transport sends).
     *
     * @return list<MessageEvent>
     */
    private function queuedMailerEvents(): array
    {
        return array_values(array_filter(self::getMailerEvents(), static fn (MessageEvent $event): bool => $event->isQueued()));
    }

    /**
     * @return list<string>
     */
    private function recipientsOf(Email $email): array
    {
        return array_values(array_map(static fn ($address): string => $address->getAddress(), $email->getTo()));
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
