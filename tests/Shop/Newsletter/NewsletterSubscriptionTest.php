<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Newsletter;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;

/**
 * Footer form and the unsubscribe link of the newsletter. `newsletter.email` is compared without case and accents and is not unique.
 */
final class NewsletterSubscriptionTest extends ShopWebTestCase
{
    private const EMAIL = 'odberatel@newsletter.test';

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

        $this->client->request('POST', '/odber-aktualit', ['subscribe_newsletter_form' => ['email' => 'neplatny', 'agreement' => '1']]);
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
        $this->assertFlash('success', 'Byli jste úspěšně odhlášeni z odběru novinek!');
        self::assertSame([[self::EMAIL, 1]], $this->subscriptions());

        // A new row is added, the old one stays
        $this->subscribe(self::EMAIL);
        $this->assertFlash('success', 'přihlásili jsme vás k oběru novinek');
        self::assertSame([[self::EMAIL, 1], [self::EMAIL, 0]], $this->subscriptions());
    }

    /**
     * MariaDB reports the number of *changed* rows, so the second UPDATE of the same row returns 0. PostgreSQL reports the
     * number of matching rows and would say "unsubscribed" again.
     */
    public function testSecondUnsubscribeSaysTheEmailIsNotThere(): void
    {
        $this->subscribe(self::EMAIL);
        $this->unsubscribe(self::EMAIL);

        $this->unsubscribe(self::EMAIL);

        $this->assertFlash('info', 'Váš e-mail se již v naší databázi nenachází!');
        self::assertSame('', $this->flashes('success'));
    }

    public function testUnknownEmail(): void
    {
        $this->unsubscribe('neznamy@newsletter.test');

        $this->assertFlash('info', 'Váš e-mail se již v naší databázi nenachází!');
    }

    /**
     * All rows equal in the collation are unsubscribed, whatever letter case the link has. The hash itself is of the
     * address in the link, i.e. case-sensitive.
     */
    public function testUnsubscribesAllLetterCases(): void
    {
        $this->insert('newsletter', ['email' => self::EMAIL]);
        $this->insert('newsletter', ['email' => 'ODBERATEL@newsletter.test']);

        $this->client->request('GET', sprintf('/odhlasit-newsletter/%s/%s', 'Odberatel@newsletter.test', md5('unsubscribe' . self::EMAIL . 'email')));
        $this->client->followRedirect();
        $this->assertFlash('danger', 'byl zadán chybný odkaz');
        self::assertSame([[self::EMAIL, 0], ['ODBERATEL@newsletter.test', 0]], $this->subscriptions());

        $this->unsubscribe('Odberatel@newsletter.test');
        $this->assertFlash('success', 'Byli jste úspěšně odhlášeni');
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
        $this->client->request('GET', sprintf('/odhlasit-newsletter/%s/%s', $email, md5('unsubscribe' . $email . 'email')));

        $this->assertRedirectsTo('/');
        $this->client->followRedirect();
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
