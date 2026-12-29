<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\Newsletter;

use CeskaKruta\Web\Tests\Support\AdminWebTestCase;
use CeskaKruta\Web\Tests\Support\OverridesEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Mailer transport of the newsletter and its switch NEWSLETTER_ENABLED + NEWSLETTER_ARTICLES_SINCE (tests: on, since 2000).
 */
final class NewsletterDeliveryTest extends AdminWebTestCase
{
    use NewsletterCronHelpers;
    use OverridesEnv;

    protected function tearDown(): void
    {
        $this->restoreEnv();

        parent::tearDown();
    }

    public function testQueuesAndSendsInOneRun(): void
    {
        $this->isolateNewsletterQueue();

        $latest = $this->insertActuality('Cron aktualita');
        $this->insertSubscriber('cron@example.test', '2025-01-01 10:00:00');

        $result = $this->runNewsletterCron();

        $queueRowId = $this->fetchInt(
            'SELECT id FROM actuality_newsletter WHERE actuality_id = :id AND email = :email',
            ['id' => $latest, 'email' => 'cron@example.test'],
        );

        self::assertSame(['queued' => 1, 'sent' => [$queueRowId]], $result);
        self::assertSame(1, $this->fetchColumnInt('actuality_newsletter', $queueRowId, 'is_sent_flag'));
        self::assertEmailCount(1);
    }

    public function testFailureOfTheMailServerKeepsTheMailInTheQueue(): void
    {
        // Newsletter transport that can not deliver (nothing listens on port 1) → sending throws
        $this->setEnv('MAILER_NEWSLETTER_DSN', 'smtp://127.0.0.1:1');
        $this->isolateNewsletterQueue();

        $latest = $this->insertActuality('Selhání');
        $row = $this->insertQueueRow($latest, 'fail@example.test');

        $result = $this->sendNewsletterBatch();

        self::assertNotNull($result->error);
        self::assertStringNotContainsString('example.test', $result->error);
        self::assertSame([], $result->sent);

        // Not delivered → must stay in the queue for the next run
        self::assertSame(0, $this->fetchColumnInt('actuality_newsletter', $row, 'is_sent_flag'));
    }

    public function testUsesNewsletterTransport(): void
    {
        $this->isolateNewsletterQueue();

        $latest = $this->insertActuality('Transport');
        $this->insertQueueRow($latest, 'transport-1@example.test');
        $this->insertQueueRow($latest, 'transport-2@example.test');

        $result = $this->runNewsletterCron();
        self::assertCount(2, $result['sent']);

        $events = $this->queuedMailerEvents();
        self::assertCount(2, $events);

        foreach ($events as $event) {
            self::assertEmailHeaderSame($event->getMessage(), 'X-Transport', 'newsletter');
        }
    }

    #[DataProvider('switchedOff')]
    public function testSwitchedOffQueuesAndSendsNothing(string $enabled): void
    {
        $this->setEnv('NEWSLETTER_ENABLED', $enabled);
        $this->isolateNewsletterQueue();

        $latest = $this->insertActuality('Neodeslat');
        $this->insertSubscriber('not-yet@example.test');
        $row = $this->insertQueueRow($latest, 'pending@example.test');

        $result = $this->sendNewsletterBatch();

        self::assertTrue($result->disabled);
        self::assertNull($result->error);
        self::assertSame(1, $this->fetchInt('SELECT COUNT(*) FROM actuality_newsletter WHERE actuality_id = :id', ['id' => $latest]), 'Nothing may be queued.');
        self::assertSame(0, $this->fetchColumnInt('actuality_newsletter', $row, 'is_sent_flag'));
        self::assertEmailCount(0);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function switchedOff(): iterable
    {
        yield ['0'];
        yield [''];
        yield ['false'];
    }

    #[DataProvider('invalidDates')]
    public function testSwitchedOnWithoutADateIsAnError(string $since): void
    {
        $this->setEnv('NEWSLETTER_ARTICLES_SINCE', $since);
        $this->isolateNewsletterQueue();

        $latest = $this->insertActuality('Neodeslat');
        $this->insertSubscriber('not-yet@example.test');

        $result = $this->sendNewsletterBatch();

        self::assertStringContainsString('NEWSLETTER_ARTICLES_SINCE', (string) $result->error);
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM actuality_newsletter WHERE actuality_id = :id', ['id' => $latest]));
        self::assertEmailCount(0);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidDates(): iterable
    {
        yield [''];
        yield ['yesterday'];
        yield ['2025-06-31'];
    }

    /**
     * The day of switching on: the latest article is old and mails of old articles were left in the queue.
     */
    public function testOnlyArticlesPublishedSinceTheDateAreSent(): void
    {
        $this->setEnv('NEWSLETTER_ARTICLES_SINCE', '2025-06-01');
        $this->isolateNewsletterQueue();

        $old = $this->insertActuality('Stará', '2025-05-31 23:59:59');
        $this->insertSubscriber('jana@example.test');
        $left = $this->insertQueueRow($old, 'left@example.test');

        self::assertSame(['queued' => 0, 'sent' => []], $this->runNewsletterCron());
        self::assertSame(0, $this->fetchColumnInt('actuality_newsletter', $left, 'is_sent_flag'));

        $this->insertActuality('Nová', '2025-06-01 00:00:00');

        self::assertCount(1, $this->runNewsletterCron()['sent']);
        self::assertSame(['Nová'], array_map(static fn ($email): null|string => $email->getSubject(), $this->sentNewsletterEmails()));
    }

    public function testArticleCreatedWhenSwitchedOffIsNotQueuedAndTheFormSaysSo(): void
    {
        self::assertStringContainsString('bude aktualita rozeslána e-mailem', $this->openForm()->filter('.alert-info')->text());

        $this->setEnv('NEWSLETTER_ENABLED', '0');
        self::ensureKernelShutdown();
        $this->client = self::createClient();

        $crawler = $this->openForm();
        self::assertSame('Rozesílání novinek e-mailem je vypnuté, aktualita se jen zobrazí na webu.', trim($crawler->filter('.alert-info')->text()));

        $this->client->submit($crawler->selectButton('Uložit')->form(), ['actuality[date]' => '2025-05-01', 'actuality[name]' => 'Jen web']);

        $id = $this->lastInsertedId('actuality');
        self::assertSame('Jen web', $this->fetchRow('actuality', $id)['name']);
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM actuality_newsletter WHERE actuality_id = :id', ['id' => $id]));
    }

    private function openForm(): Crawler
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/aktuality/pridat');
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
