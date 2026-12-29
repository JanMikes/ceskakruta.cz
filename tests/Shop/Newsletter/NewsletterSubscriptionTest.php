<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Newsletter;

use CeskaKruta\Web\Services\NewsletterSubscriptionService;
use CeskaKruta\Web\Tests\Support\ShopWebTestCase;

/**
 * Footer form and the unsubscribe link of the newsletter. `newsletter.email` is compared without case and accents and is not unique.
 */
final class NewsletterSubscriptionTest extends ShopWebTestCase
{
    private const EMAIL = 'odberatel@newsletter.test';
    private const UNSUBSCRIBED = 'Hotovo, na tuto adresu už novinky posílat nebudeme.';

    public function testSubscribes(): void
    {
        $this->subscribe(self::EMAIL);
        $this->assertFlash('success', 'přihlásili jsme vás k oběru novinek');

        $row = $this->fetchRow('newsletter', $this->lastInsertedId('newsletter'));
        self::assertSame(['email' => self::EMAIL, 'active_flag' => 1, 'del_flag' => 0], self::only($row, 'email', 'active_flag', 'del_flag'));
    }

    public function testExistingSubscriberInAnyLetterCaseIsNotDuplicated(): void
    {
        $this->subscribe(self::EMAIL);
        $this->subscribe(self::EMAIL);
        $this->assertFlash('warning', 'již v minulosti přihlášen');
        $this->subscribe('Odberatel@Newsletter.TEST');
        $this->assertFlash('warning', 'již v minulosti přihlášen');

        self::assertSame([[self::EMAIL, 0]], $this->subscriptions());
    }

    /**
     * Invalid form is ignored without any message.
     */
    public function testInvalidFormIsSilentlyIgnored(): void
    {
        $count = $this->fetchInt('SELECT COUNT(*) FROM newsletter');

        $this->client->request('POST', '/odber-aktualit', ['subscribe_newsletter_form' => ['email' => 'neplatny', 'agreement' => '1', '_token' => 'csrf-token']]);
        $this->assertRedirectsTo('/');
        $this->client->request('GET', '/odber-aktualit');
        $this->assertRedirectsTo('/');

        self::assertSame($count, $this->fetchInt('SELECT COUNT(*) FROM newsletter'));
        $this->client->followRedirect();
        self::assertSame('', $this->flashes('danger') . $this->flashes('warning') . $this->flashes('success'));
    }

    public function testUnsubscribesAndSubscribesAgain(): void
    {
        $this->subscribe(self::EMAIL);

        $this->unsubscribe(self::EMAIL);
        $this->assertFlash('success', self::UNSUBSCRIBED);
        self::assertSame([[self::EMAIL, 1]], $this->subscriptions());

        // A new row is added, the old one stays
        $this->subscribe(self::EMAIL);
        $this->assertFlash('success', 'přihlásili jsme vás k oběru novinek');
        self::assertSame([[self::EMAIL, 1], [self::EMAIL, 0]], $this->subscriptions());
    }

    public function testAnswerIsTheSameForAnAddressThatIsNotSubscribed(): void
    {
        $this->subscribe(self::EMAIL);

        foreach ([self::EMAIL, self::EMAIL, 'neznamy@newsletter.test'] as $email) {
            $this->unsubscribe($email);
            $this->assertFlash('success', self::UNSUBSCRIBED);
            self::assertSame('', $this->flashes('info') . $this->flashes('warning'));
        }
    }

    /**
     * Newsletters sent by the old web.
     */
    public function testOldLinksWorkUntilTheEndOf2027(): void
    {
        $url = sprintf('/odhlasit-newsletter/%s/%s', self::EMAIL, md5('unsubscribe' . self::EMAIL . 'email'));
        $this->subscribe(self::EMAIL);

        $this->freezeTime('2028-01-01 00:00:00');
        foreach (['GET', 'POST'] as $method) {
            $this->client->request($method, $url);
            $this->assertRedirectsTo('/');
            $this->client->followRedirect();
            $this->assertFlash('danger', 'odkaz pro odhlášení z odběru novinek není platný');
        }
        self::assertSame([[self::EMAIL, 0]], $this->subscriptions());

        $this->freezeTime('2027-12-31 23:00:00');
        $this->client->submit($this->client->request('GET', $url)->selectButton('Odhlásit odběr')->form());
        $this->assertRedirectsTo('/');
        self::assertSame([[self::EMAIL, 1]], $this->subscriptions());
    }

    /**
     * All rows equal in the collation are unsubscribed, whatever letter case the link has. The hash itself is of the
     * address in the link, i.e. case-sensitive.
     */
    public function testUnsubscribesAllLetterCases(): void
    {
        $this->insert('newsletter', ['email' => self::EMAIL]);
        $this->insert('newsletter', ['email' => 'ODBERATEL@newsletter.test']);

        $this->client->request('GET', sprintf('/odhlasit-newsletter/%s/%s', 'Odberatel@newsletter.test', $this->hash(self::EMAIL)));
        $this->client->followRedirect();
        $this->assertFlash('danger', 'odkaz pro odhlášení z odběru novinek není platný');
        self::assertSame([[self::EMAIL, 0], ['ODBERATEL@newsletter.test', 0]], $this->subscriptions());

        $this->unsubscribe('Odberatel@newsletter.test');
        $this->assertFlash('success', self::UNSUBSCRIBED);
        self::assertSame([[self::EMAIL, 1], ['ODBERATEL@newsletter.test', 1]], $this->subscriptions());
    }

    /**
     * SUSPECTED BUG: rows already waiting in the queue are not removed, so the newsletter still comes after unsubscribing.
     */
    public function testAlreadyQueuedNewsletterStaysInTheQueue(): void
    {
        $this->insert('newsletter', ['email' => self::EMAIL]);
        $actuality = $this->insert('actuality', ['date' => '2025-06-01', 'name' => 'Aktualita', 'text' => 'Text', 'text_full' => 'Text']);
        $queued = $this->insert('actuality_newsletter', ['actuality_id' => $actuality, 'email' => self::EMAIL]);

        $this->unsubscribe(self::EMAIL);

        self::assertSame(['is_sent_flag' => 0, 'active_flag' => 1, 'del_flag' => 0], self::only($this->fetchRow('actuality_newsletter', $queued), 'is_sent_flag', 'active_flag', 'del_flag'));
    }

    private function subscribe(string $email): void
    {
        $crawler = $this->client->request('GET', '/kontakt');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action="/odber-aktualit"]')->form(), [
            'subscribe_newsletter_form[email]' => $email,
            'subscribe_newsletter_form[agreement]' => true,
        ]);

        // Back to the page with the form
        $this->assertRedirectsTo('/kontakt');
        $this->client->followRedirect();
    }

    private function unsubscribe(string $email): void
    {
        $crawler = $this->client->request('GET', sprintf('/odhlasit-newsletter/%s/%s', $email, $this->hash($email)));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($email, self::text($crawler->filter('section.content-section')));

        $this->client->submit($crawler->selectButton('Odhlásit odběr')->form());
        $this->assertRedirectsTo('/');
        $this->client->followRedirect();
    }

    private function hash(string $email): string
    {
        return self::getContainer()->get(NewsletterSubscriptionService::class)->unsubscribeHash($email);
    }

    /**
     * @return list<array{string, int}> e-mail, del_flag
     */
    private function subscriptions(): array
    {
        return array_map(
            static fn (array $row): array => [self::stringValue($row['email']), self::intValue($row['del_flag'])],
            $this->connection()->fetchAllAssociative('SELECT email, del_flag FROM newsletter WHERE email = :email ORDER BY id', ['email' => self::EMAIL]),
        );
    }
}
