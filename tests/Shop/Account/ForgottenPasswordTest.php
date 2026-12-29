<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Account;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;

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
        self::assertSame(['user_id' => self::CUSTOMER_ID, 'token' => hash('sha256', $token), 'active_flag' => 1], self::only($row, 'user_id', 'token', 'active_flag'));
        $validUntil = new \DateTimeImmutable(self::stringValue($row['valid_until']));
        self::assertEqualsWithDelta($startedAt->modify('+12 hours')->getTimestamp(), $validUntil->getTimestamp(), 30);

        $this->setNewPassword($token, 'nove-heslo');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $this->assertLoggedInAs(self::CUSTOMER_EMAIL);
        $this->assertNewPassword('nove-heslo', self::CUSTOMER_ID);

        // The link works once
        $this->client->request('GET', '/logout');
        $this->assertTokenRefused($token);

        $this->login();
        $this->assertNotLoggedIn();
        $this->login(password: 'nove-heslo');
        $this->assertLoggedInAs(self::CUSTOMER_EMAIL);
    }

    /**
     * The account is found by the collation ci_ai of the column. The mail goes to the address of the account, not to the typed one.
     */
    public function testEmailInAnotherLetterCase(): void
    {
        $this->requestReset('CUSTOMER@example.test');

        $this->assertRedirectsTo('/');
        $emails = $this->sentEmails();
        self::assertCount(1, $emails);
        self::assertSame(self::CUSTOMER_EMAIL, self::recipient($emails[0]));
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

    public function testAnswerIsTheSameForAnUnknownEmail(): void
    {
        $pages = [];
        foreach (['neznamy@account.test' => 0, self::CUSTOMER_EMAIL => 1] as $email => $mails) {
            $this->requestReset($email);

            $this->assertRedirectsTo('/');
            self::assertCount($mails, $this->sentEmails());
            $this->client->followRedirect();
            $this->assertFlash('success', 'Pokud je tento e-mail u nás zaregistrován, poslali jsme na něj odkaz');
            $pages[] = $this->flashes('success');
        }

        self::assertSame($pages[0], $pages[1]);
    }

    public function testNewLinkEndsTheOlderOnes(): void
    {
        $sameEmail = $this->insert('user', ['email' => 'CUSTOMER@example.test', 'password' => 'old']);
        $this->insertToken('stejny-email', '+1 hour', ['user_id' => $sameEmail]);
        $this->insertToken('cizi', '+1 hour', ['user_id' => 3]);

        $first = $this->mailedToken();
        $second = $this->mailedToken();

        $this->assertTokenRefused($first);
        $this->assertTokenRefused('stejny-email');
        $this->setNewPassword($second, 'nove-heslo');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');

        $this->client->restart();
        $this->setNewPassword('cizi', 'nove-heslo');
        $this->assertRedirectsTo('/uzivatel/muj-ucet');
    }

    #[DataProvider('emailsForTheLimit')]
    public function testThreeMailsPerHourForOneEmail(string $email, string $spelling): void
    {
        for ($i = 1; $i <= 3; ++$i) {
            $this->requestReset($i === 2 ? $spelling : $email);
            $this->assertRedirectsTo('/');
        }

        $sent = count($this->sentEmails());
        $this->requestReset($email);
        self::assertResponseStatusCodeSame(429);
        self::assertCount($sent, $this->sentEmails());
        self::assertStringContainsString('Příliš mnoho žádostí o obnovení hesla, zkuste to prosím znovu za 60 minut.', self::text($this->client->getCrawler()->filter('form[name="request_password_reset_form"]')));

        $this->requestReset('osoba@account.test');
        $this->assertRedirectsTo('/');
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function emailsForTheLimit(): \Generator
    {
        yield 'customer' => [self::CUSTOMER_EMAIL, 'CUSTOMER@example.test'];
        yield 'nobody, with the same answers' => ['neznamy@account.test', 'Neznamy@account.test'];
    }

    public function testTwentyRequestsPerHourFromOneAddress(): void
    {
        // Every address of the same IPv6 network counts
        for ($i = 1; $i <= 20; ++$i) {
            $this->client->setServerParameter('REMOTE_ADDR', '2001:db8:1:2::' . $i);
            $this->requestReset(sprintf('osoba%d@account.test', $i));
            $this->assertRedirectsTo('/');
        }

        $this->requestReset(self::CUSTOMER_EMAIL);
        self::assertResponseStatusCodeSame(429);
        self::assertCount(0, $this->sentEmails());

        $this->client->setServerParameter('REMOTE_ADDR', '2001:db8:1:3::1');
        $this->requestReset(self::CUSTOMER_EMAIL);
        $this->assertRedirectsTo('/');
        self::assertCount(1, $this->sentEmails());
    }

    public function testLinkMovesTheTokenOutOfTheAddress(): void
    {
        $token = $this->mailedToken();

        // Opening the link does not use it up (a scanner of mails can be the first one)
        $this->client->request('GET', '/obnoveni-hesla/' . $token);
        $this->client->restart();
        $this->client->request('GET', '/obnoveni-hesla/' . $token);
        $this->assertRedirectsTo('/obnoveni-hesla');
        self::assertResponseHeaderSame('Referrer-Policy', 'same-origin');
        self::assertStringNotContainsString($token, serialize($this->client->getRequest()->getSession()->all()));

        $page = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($token, $page->html());
    }

    public function testSessionHasANewIdAfterTheReset(): void
    {
        $this->insertToken('platny', '+1 hour');
        $this->client->request('GET', '/obnoveni-hesla/platny');
        $before = $this->sessionId();

        $this->setNewPassword('platny', 'nove-heslo');

        self::assertNotSame($before, $this->sessionId());
        $this->assertLoggedInAs(self::CUSTOMER_EMAIL);
    }

    public function testFormWithoutALinkIsRefused(): void
    {
        $this->client->request('GET', '/obnoveni-hesla');

        $this->assertRedirectsTo('/zapomenute-heslo');
        $this->client->followRedirect();
        $this->assertFlash('danger', 'Neplatný odkaz pro obnovu hesla');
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

    public function testOnlyTheExactTokenIsAccepted(): void
    {
        $this->insertToken('abcdef0123', '+1 hour');

        $this->assertTokenRefused('ABCDEF0123');
        // Neither the value from the table
        $this->assertTokenRefused(hash('sha256', 'abcdef0123'));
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
        $this->client->followRedirect();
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

        $this->assertNewPassword('nove-heslo', $inactive);
    }

    private function requestReset(string $email): void
    {
        $crawler = $this->client->request('GET', '/zapomenute-heslo');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="request_password_reset_form"]')->form(), [
            'request_password_reset_form[email]' => $email,
        ]);
    }

    private function mailedToken(): string
    {
        $this->requestReset(self::CUSTOMER_EMAIL);
        self::assertSame(1, preg_match('~/obnoveni-hesla/([0-9a-f]{30})\b~', self::mailText(array_last($this->sentEmails()) ?? new Email()), $matches));

        return $matches[1];
    }

    private function setNewPassword(string $token, string $password): void
    {
        $this->client->request('GET', '/obnoveni-hesla/' . $token);
        $this->assertRedirectsTo('/obnoveni-hesla');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="change_password_form"]')->form(), [
            'change_password_form[password]' => $password,
        ]);
    }

    private function assertTokenRefused(string $token): void
    {
        $this->client->request('GET', '/obnoveni-hesla/' . $token);
        $this->assertRedirectsTo('/obnoveni-hesla');
        $this->client->followRedirect();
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
            'token' => hash('sha256', $token),
            'valid_until' => (new \DateTimeImmutable($validUntil))->format('Y-m-d H:i:s'),
        ]);
    }
}
