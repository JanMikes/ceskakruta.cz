<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\Newsletter;

use CeskaKruta\Web\Tests\Support\AdminWebTestCase;

/**
 * Characterization for the migration to PostgreSQL: addresses differing only in letter case are one address for the queue.
 * It is done by the collation of SELECT DISTINCT, NOT EXISTS and the unique key (email, actuality_id) with ON CONFLICT DO NOTHING.
 */
final class NewsletterQueueCollationTest extends AdminWebTestCase
{
    use NewsletterCronHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->isolateNewsletterQueue();
    }

    public function testCronQueuesAddressOnceWhateverTheLetterCase(): void
    {
        $actuality = $this->insertActuality('Nejnovější');
        $this->insertSubscriber('jana@newsletter.test');
        $this->insertSubscriber('JANA@newsletter.test');
        $this->insertSubscriber('Petr@newsletter.test');

        self::assertSame(2, $this->runNewsletterCron()['queued']);

        self::assertSame(['jana@newsletter.test', 'petr@newsletter.test'], $this->queued($actuality));
        self::assertEmailCount(2);
        self::assertSame(0, $this->runNewsletterCron()['queued']);
    }

    public function testCronDoesNotQueueAddressQueuedInAnotherLetterCase(): void
    {
        $actuality = $this->insertActuality('Nejnovější');
        $this->insertQueueRow($actuality, 'JANA@newsletter.test', sent: 1);
        $this->insertSubscriber('jana@newsletter.test');

        self::assertSame(['queued' => 0, 'sent' => []], $this->runNewsletterCron());
    }

    public function testCreatedActualityQueuesAddressOnceWhateverTheLetterCase(): void
    {
        $this->insertSubscriber('jana@newsletter.test');
        $this->insertSubscriber('Jana@Newsletter.test');
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/admin/aktuality/pridat');
        $this->client->submit($crawler->selectButton('Uložit')->form(), [
            'actuality[date]' => '2025-05-01',
            'actuality[name]' => 'Nová aktualita',
            'actuality[text]' => '<p>Email</p>',
            'actuality[text_full]' => '<p>Web</p>',
        ]);

        self::assertSame(['jana@newsletter.test'], $this->queued($this->lastInsertedId('actuality')));
    }

    /**
     * The queue has no foreign key check of the subscriber, the unique key alone refuses the duplicate.
     */
    public function testUniqueKeyOfTheQueueIsCaseInsensitive(): void
    {
        $actuality = $this->insertActuality('Nejnovější');
        $this->insertQueueRow($actuality, 'jana@newsletter.test');

        $inserted = $this->connection()->executeStatement(
            'INSERT INTO actuality_newsletter (actuality_id, email, ins_dt) VALUES (:id, :email, NOW()) ON CONFLICT DO NOTHING',
            ['id' => $actuality, 'email' => 'JANA@newsletter.test'],
        );

        self::assertSame(0, $inserted);
    }

    /**
     * @return list<string> lower case, which of the variants wins is up to the database
     */
    private function queued(int $actualityId): array
    {
        $emails = $this->connection()->fetchFirstColumn('SELECT email FROM actuality_newsletter WHERE actuality_id = :id ORDER BY email', ['id' => $actualityId]);

        return array_map(static fn (mixed $email): string => is_string($email) ? strtolower($email) : '', $emails);
    }
}
