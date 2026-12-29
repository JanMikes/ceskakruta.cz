<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Account;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;

final class ForgottenPasswordTest extends ShopWebTestCase
{
    public function testResetsThePasswordByTheMailedLink(): void
    {
        $startedAt = new \DateTimeImmutable();
        $this->requestReset(self::CUSTOMER_EMAIL);

        $this->assertRedirectsTo('/');
        $emails = $this->sentEmails();
        self::assertCount(1, $emails);
        self::assertSame('Obnovení hesla na ČeskáKrůta.cz', $emails[0]->getSubject());
        self::assertSame(self::CUSTOMER_EMAIL, self::recipient($emails[0]));
        self::assertSame(1, preg_match('~/obnoveni-hesla/([0-9a-f]{30})\b~', self::mailText($emails[0]), $matches));
        $token = $matches[1];

        $row = $this->fetchRow('password_reset_token', $this->lastInsertedId('password_reset_token'));
        self::assertSame(['user_id' => self::CUSTOMER_ID, 'token' => $token, 'active_flag' => 1], self::only($row, 'user_id', 'token', 'active_flag'));
        $validUntil = new \DateTimeImmutable(self::stringValue($row['valid_until']));
        self::assertEqualsWithDelta($startedAt->modify('+12 hours')->getTimestamp(), $validUntil->getTimestamp(), 30);

        $this->setNewPassword($token, 'nove-heslo');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $this->assertLoggedInAs(self::CUSTOMER_EMAIL);
        self::assertSame(md5('test1nove-heslotest2'), $this->fetchRow('user', self::CUSTOMER_ID)['password']);

        // The link works once
        $this->client->request('GET', '/logout');
        $this->assertTokenRefused($token);

        $this->login();
        $this->assertNotLoggedIn();
        $this->login(password: 'nove-heslo');
        $this->assertLoggedInAs(self::CUSTOMER_EMAIL);
    }

    /**
     * The account is found by the collation ci_ai of the column. The mail goes to the address as typed, not to the one of the account.
     */
    public function testEmailInAnotherLetterCase(): void
    {
        $this->requestReset('CUSTOMER@example.test');

        $this->assertRedirectsTo('/');
        $emails = $this->sentEmails();
        self::assertCount(1, $emails);
        self::assertSame('CUSTOMER@example.test', self::recipient($emails[0]));
        self::assertSame(self::CUSTOMER_ID, $this->fetchColumnInt('password_reset_token', $this->lastInsertedId('password_reset_token'), 'user_id'));
    }

    /**
     * Accents are equal for the database too, but the validation of the form does not let such an address in. (Otherwise
     * the reset link of somebody's account would be sent to a foreign mailbox.)
     */
    public function testEmailWithAccentsIsRefusedByTheForm(): void
    {
        foreach (['cüstomer@example.test', 'customer@éxample.test'] as $email) {
            $this->requestReset($email);
            self::assertResponseStatusCodeSame(422);
        }
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM password_reset_token'));
    }

    public function testUnknownEmail(): void
    {
        $this->requestReset('neznamy@account.test');

        $this->assertRedirectsTo('/zapomenute-heslo');
        self::assertCount(0, $this->sentEmails());
        $this->client->followRedirect();
        $this->assertFlash('danger', 'Tento e-mail u nás není zaregistrován.');
    }

    public function testExpiredUsedAndUnknownTokensAreRefused(): void
    {
        $this->insertToken('expired', '-1 minute');
        $this->insertToken('used', '+1 hour', ['active_flag' => 0]);
        $this->insertToken('deleted', '+1 hour', ['del_flag' => 1]);

        foreach (['expired', 'used', 'deleted', 'unknown'] as $token) {
            $this->assertTokenRefused($token);
        }
    }

    /**
     * The query compares the token with the collation ci_ai, as MariaDB did.
     */
    public function testTokenIsCaseInsensitive(): void
    {
        $this->insertToken('abcdef0123', '+1 hour');

        $this->setNewPassword('ABCDEF0123', 'nove-heslo');

        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $this->client->request('GET', '/logout');
        $this->assertTokenRefused('abcdef0123');
    }

    public function testShortPasswordKeepsTheTokenValid(): void
    {
        $this->insertToken('platny', '+1 minute');

        $this->setNewPassword('platny', '12345');
        self::assertResponseStatusCodeSame(422);

        $this->setNewPassword('platny', '123456');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
    }

    /**
     * The password is changed in all accounts with the e-mail, one of an admin among them is enough.
     */
    public function testAdminNeedsALongerPassword(): void
    {
        $this->insert('user', ['email' => 'CUSTOMER@example.test', 'password' => 'x', 'is_admin' => 1]);
        $this->insertToken('platny', '+1 hour');

        $this->setNewPassword('platny', 'jedenact-11');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Musí obsahovat minimálně 12 znaků.', self::text($this->client->getCrawler()->filter('form[name="change_password_form"]')));

        $this->setNewPassword('platny', 'dvanact-1212');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
    }

    /**
     * Also the links of another account with the same e-mail, its password was changed too.
     */
    public function testResetInvalidatesAllOtherLinks(): void
    {
        $sameEmail = $this->insert('user', ['email' => 'CUSTOMER@example.test', 'password' => 'old']);
        $this->insertToken('prvni', '+1 hour');
        $this->insertToken('druhy', '+1 hour');
        $this->insertToken('stejny-email', '+1 hour', ['user_id' => $sameEmail]);
        $this->insertToken('cizi', '+1 hour', ['user_id' => 3]);

        $this->setNewPassword('druhy', 'nove-heslo');
        $this->client->request('GET', '/logout');

        foreach (['prvni', 'druhy', 'stejny-email'] as $token) {
            $this->assertTokenRefused($token);
        }
        $this->client->request('GET', '/obnoveni-hesla/cizi');
        self::assertResponseIsSuccessful();
    }

    public function testLinkOfADeactivatedAccountIsRefused(): void
    {
        $this->insertToken('zruseny', '+1 hour');
        $this->connection()->update('"user"', ['active_flag' => 0], ['id' => self::CUSTOMER_ID]);

        $this->assertTokenRefused('zruseny');
    }

    /**
     * SUSPECTED BUG: the password is updated by e-mail (UserService::changePassword), so it changes also in inactive and
     * deleted accounts with the same address.
     */
    public function testPasswordIsChangedInAllAccountsWithTheEmail(): void
    {
        $inactive = $this->insert('user', ['email' => 'CUSTOMER@example.test', 'password' => 'old', 'active_flag' => 0]);
        $this->insertToken('platny', '+1 hour');

        $this->setNewPassword('platny', 'nove-heslo');

        self::assertSame(md5('test1nove-heslotest2'), $this->fetchRow('user', $inactive)['password']);
    }

    private function requestReset(string $email): void
    {
        $crawler = $this->client->request('GET', '/zapomenute-heslo');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="request_password_reset_form"]')->form(), [
            'request_password_reset_form[email]' => $email,
        ]);
    }

    private function setNewPassword(string $token, string $password): void
    {
        $crawler = $this->client->request('GET', '/obnoveni-hesla/' . $token);
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="change_password_form"]')->form(), [
            'change_password_form[password]' => $password,
        ]);
    }

    private function assertTokenRefused(string $token): void
    {
        $this->client->request('GET', '/obnoveni-hesla/' . $token);
        $this->assertRedirectsTo('/zapomenute-heslo');
        $this->client->followRedirect();
        $this->assertFlash('danger', 'Neplatný odkaz pro obnovu hesla');
    }

    /**
     * @param array<string, scalar> $columns
     */
    private function insertToken(string $token, string $validUntil, array $columns = []): void
    {
        $this->insert('password_reset_token', $columns + [
            'user_id' => self::CUSTOMER_ID,
            'token' => $token,
            'valid_until' => (new \DateTimeImmutable($validUntil))->format('Y-m-d H:i:s'),
        ]);
    }
}
