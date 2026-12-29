<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Shop\Account;

use CeskaKruta\Web\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RegistrationTest extends ShopWebTestCase
{
    public function testRegistersAndLogsIn(): void
    {
        $this->register('Nova.Zakaznice@account.test', 'heslo-123', 'Nová Zákaznice', '+420777000111');

        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        $emails = $this->sentEmails();
        self::assertCount(1, $emails);
        self::assertSame('Potvrzení registrace účtu na ceskakruta.cz', $emails[0]->getSubject());
        self::assertSame('info@ceskakruta.cz', $emails[0]->getFrom()[0]->getAddress());
        self::assertSame('Nova.Zakaznice@account.test', self::recipient($emails[0]));

        $user = $this->fetchRow('user', $this->lastInsertedId('user'));
        self::assertSame([
            'name' => 'Nová Zákaznice',
            'email' => 'Nova.Zakaznice@account.test', // the letter case is kept
            'preferred_place_id' => null,
            'phone' => '+420777000111',
            'is_admin' => 0,
            'allow_wholesale' => 0,
            'active_flag' => 1,
            'del_flag' => 0,
        ], self::only($user, 'name', 'email', 'preferred_place_id', 'phone', 'is_admin', 'allow_wholesale', 'active_flag', 'del_flag'));
        $this->assertNewPassword('heslo-123', $this->lastInsertedId('user'));

        $this->client->followRedirect();
        $this->assertFlash('success', 'Úspěšně jste se zaregistrovali a rovnou jsme vás přihlásili.');
        $this->assertLoggedInAs('Nova.Zakaznice@account.test');
    }

    public function testSessionHasANewIdAndKeepsTheCart(): void
    {
        $this->addToCart(self::MEAT);
        $before = $this->sessionId();

        $this->register('kosik@account.test', 'heslo-123');

        self::assertNotSame($before, $this->sessionId());
        self::assertCount(1, $this->cartLines());
        $this->assertLoggedInAs('kosik@account.test');
    }

    public function testNameAndPhoneAreOptional(): void
    {
        $this->register('bezejmenna@account.test', 'heslo-123');

        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        self::assertSame(['name' => null, 'phone' => null], self::only($this->fetchRow('user', $this->lastInsertedId('user')), 'name', 'phone'));
    }

    /**
     * Duplicates in another letter case are recognised only by the collation ci_ai of the column.
     */
    #[DataProvider('existingEmails')]
    public function testExistingEmailIsRefused(string $email): void
    {
        $users = $this->usersCount();

        $this->register($email, 'jine-heslo');

        $this->assertRedirectsTo('/prihlaseni');
        self::assertCount(0, $this->sentEmails());
        $this->client->followRedirect();
        $this->assertFlash('danger', 'Tento e-mail je u nás již zaregistrován');
        self::assertSame($users, $this->usersCount());
        $this->assertNotLoggedIn();
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function existingEmails(): \Generator
    {
        yield 'same' => [self::CUSTOMER_EMAIL];
        yield 'other case' => ['Customer@Example.TEST'];
    }

    /**
     * SUSPECTED BUG: only active accounts count and the column is not unique, so an address of a deactivated account can be
     * registered again. The table then has two rows with one e-mail, although UserService updates accounts by e-mail.
     */
    public function testEmailOfAnInactiveAccountCanBeRegisteredAgain(): void
    {
        $this->insert('user', ['email' => 'byvaly@account.test', 'password' => 'x', 'active_flag' => 0]);

        $this->register('byvaly@account.test', 'heslo-123');

        $this->assertRedirectsTo('/uzivatel/muj-ucet');
        self::assertSame(2, $this->fetchInt('SELECT COUNT(*) FROM "user" WHERE email = :email', ['email' => 'byvaly@account.test']));
        $this->assertLoggedInAs('byvaly@account.test');
    }

    #[DataProvider('invalidData')]
    public function testValidation(string $email, string $password, string $message): void
    {
        $users = $this->usersCount();

        $this->register($email, $password);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, self::text($this->client->getCrawler()->filter('form[name="registration_form"]')));
        self::assertSame($users, $this->usersCount());
    }

    /**
     * @return \Generator<string, array{string, string, string}>
     */
    public static function invalidData(): \Generator
    {
        yield 'bad e-mail' => ['neplatny', 'heslo-123', 'Tato hodnota není platná e-mailová adresa.'];
        yield 'e-mail refused by the mailer' => ['jan.@seznam.cz', 'heslo-123', 'Tato hodnota není platná e-mailová adresa.'];
        yield 'short password' => ['kratke@account.test', '12345', 'Tato hodnota je příliš krátká.'];
    }

    /**
     * Longer than the column: MariaDB cut the value, PostgreSQL would end with an error 500.
     */
    public function testTooLongNameAndEmailAreRefused(): void
    {
        $users = $this->usersCount();

        $this->register('dlouhe-jmeno@account.test', 'heslo-123', name: str_repeat('ž', 101));
        self::assertResponseStatusCodeSame(422);

        $this->register(str_repeat('a', 60) . '@' . str_repeat('b', 45) . '.test', 'heslo-123');
        self::assertResponseStatusCodeSame(422);

        self::assertSame($users, $this->usersCount());

        $this->register('dlouhe-jmeno@account.test', 'heslo-123', name: str_repeat('ž', 100));
        self::assertSame(str_repeat('ž', 100), $this->fetchRow('user', $this->lastInsertedId('user'))['name']);
    }

    /**
     * SUSPECTED BUG: empty required fields (the browser does not allow them) end with an error 500, the form puts null into
     * the non-nullable string property before NotBlank gets a chance.
     */
    #[DataProvider('emptyFields')]
    public function testEmptyRequiredFieldIsAnError(string $email, string $password): void
    {
        $this->register($email, $password);

        self::assertResponseStatusCodeSame(500);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function emptyFields(): \Generator
    {
        yield 'e-mail' => ['', 'heslo-123'];
        yield 'password' => ['zadne@account.test', ''];
    }

    private function register(string $email, string $password, string $name = '', string $phone = ''): void
    {
        $crawler = $this->client->request('GET', '/registrace');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="registration_form"]')->form(), [
            'registration_form[name]' => $name,
            'registration_form[email]' => $email,
            'registration_form[phone]' => $phone,
            'registration_form[password]' => $password,
        ]);
    }

    private function usersCount(): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM "user"');
    }
}
