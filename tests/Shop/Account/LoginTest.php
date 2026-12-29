<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Account;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class LoginTest extends ShopWebTestCase
{
    public function testLoginAndLogout(): void
    {
        $this->login();
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $this->assertLoggedInAs(self::CUSTOMER_EMAIL);

        // Pages for guests lead a logged-in customer to the account
        foreach (['/prihlaseni', '/registrace', '/zapomenute-heslo', '/obnoveni-hesla'] as $url) {
            $this->client->request('GET', $url);
            $this->assertRedirectsTo('/uzivatel/muj-ucet');
        }

        $this->client->request('GET', '/logout');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $this->client->submit($this->client->followRedirect()->selectButton('Odhlásit se')->form());
        $this->assertRedirectsTo('/');
        $this->assertNotLoggedIn();
    }

    /**
     * Passwords set before 12/2026: md5(leading salt + password + trailing salt), salts from the environment.
     */
    public function testOldPasswordIsSaltedMd5(): void
    {
        $this->insertUser('hash@account.test', md5('test1Žluťoučký kůň 1test2'));

        $this->login('hash@account.test', 'Žluťoučký kůň 1');

        $this->assertLoggedInAs('hash@account.test');
    }

    /**
     * The e-mail is matched by the case- and accent-insensitive collation ci_ai of the column.
     */
    #[DataProvider('equalEmails')]
    public function testEmailIsCaseInsensitive(string $stored, string $typed): void
    {
        $this->insertUser($stored);

        $this->login($typed, 'heslo-123');

        $this->assertLoggedInAs($stored);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function equalEmails(): \Generator
    {
        yield 'upper case typed' => ['pavel@account.test', 'PAVEL@Account.Test'];
        yield 'upper case stored' => ['Pavel@Account.Test', 'pavel@account.test'];
        yield 'accent typed' => ['pavel@account.test', 'pável@account.test'];
        yield 'spaces around (trimmed by Symfony, not by the collation)' => ['pavel@account.test', ' pavel@account.test '];
    }

    public function testWrongPassword(): void
    {
        // The password itself is case-sensitive
        $this->login(password: 'Customer-Password');

        $this->assertRedirectsTo('/prihlaseni');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Neplatné přihlašovací údaje.', self::text($crawler->filter('form[action="/prihlaseni"] .alert-danger')));
        self::assertSame(self::CUSTOMER_EMAIL, $crawler->filter('input[name="_username"]')->attr('value'));
        $this->assertNotLoggedIn();
    }

    public function testFormNeedsItsToken(): void
    {
        $this->client->request('POST', '/prihlaseni', ['_username' => self::CUSTOMER_EMAIL, '_password' => self::CUSTOMER_PASSWORD]);

        $this->assertRedirectsTo('/prihlaseni');
        $this->assertNotLoggedIn();
    }

    #[DataProvider('unusableAccounts')]
    public function testInactiveOrDeletedAccountCanNotLogIn(int $active, int $deleted): void
    {
        $this->insertUser('zruseny@account.test', columns: ['active_flag' => $active, 'del_flag' => $deleted]);

        $this->login('zruseny@account.test', 'heslo-123');

        $this->assertRedirectsTo('/prihlaseni');
        $this->assertNotLoggedIn();
    }

    /**
     * @return \Generator<string, array{int, int}>
     */
    public static function unusableAccounts(): \Generator
    {
        yield 'inactive' => [0, 0];
        yield 'deleted' => [1, 1];
    }

    public function testDeactivatedAccountIsLoggedOutWithTheNextRequest(): void
    {
        $this->login();
        $this->assertLoggedInAs(self::CUSTOMER_EMAIL);

        $this->connection()->update('"user"', ['active_flag' => 0], ['id' => self::CUSTOMER_ID]);

        $this->assertNotLoggedIn();
    }

    /**
     * The e-mail is not unique in the database. The account with the lowest id is used.
     */
    public function testTheOldestOfDuplicateAccountsIsUsed(): void
    {
        $this->insertUser('dvojity@account.test', md5('test1prvni-heslotest2'), ['name' => 'První']);
        $this->insertUser('Dvojity@account.test', columns: ['name' => 'Druhý']);

        $this->login('dvojity@account.test', 'heslo-123');
        $this->assertNotLoggedIn();

        $this->login('dvojity@account.test', 'prvni-heslo');
        $this->assertLoggedInAs('dvojity@account.test');
        self::assertStringContainsString('Jméno: První', $this->accountPage());
    }

    public function testCompanyInvoicingFlagIsRead(): void
    {
        $this->insertUser('firma@account.test', columns: ['company_invoicing' => 1, 'company_name' => 'Firma s.r.o.', 'company_id' => '12345678']);
        $this->insertUser('osoba@account.test', columns: ['company_invoicing' => 0, 'company_name' => 'Firma s.r.o.', 'company_id' => '12345678']);

        $this->login('firma@account.test', 'heslo-123');
        self::assertStringContainsString('Fakturovat na společnost: Firma s.r.o. (12345678)', $this->accountPage());

        $this->logout();
        $this->login('osoba@account.test', 'heslo-123');
        self::assertStringContainsString('Fakturovat na společnost: Ne', $this->accountPage());
    }

    private function accountPage(): string
    {
        return self::text($this->client->request('GET', '/uzivatel/muj-ucet')->filter('section table'));
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    private function insertUser(string $email, null|string $hash = null, array $columns = []): int
    {
        return $this->insert('user', $columns + ['email' => $email, 'password' => $hash ?? md5('test1heslo-123test2'), 'name' => 'Pavel']);
    }
}
