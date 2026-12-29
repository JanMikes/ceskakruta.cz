<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\Shell;

use CeskaKruta\Web\Tests\Support\AdminWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN §2.2
 */
final class ChangePasswordTest extends AdminWebTestCase
{
    private const NEW_PASSWORD = 'new-secret-of-admin';

    public function testChangesPassword(): void
    {
        $token = $this->insert('password_reset_token', ['user_id' => self::ADMIN_ID, 'token' => 'otevreny', 'valid_until' => (new \DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s')]);
        $this->loginAsAdmin();

        $this->submit(self::ADMIN_PASSWORD, self::NEW_PASSWORD, self::NEW_PASSWORD);

        $this->assertRedirectsTo('/admin/zmena-hesla');
        $this->client->followRedirect();
        $this->assertFlash('Heslo bylo úspěšně změněno!');

        // Same format as fixtures / old app: MD5(SECURITY_SALT_1 . password . SECURITY_SALT_2), test salts from .env.test
        self::assertSame(md5('test1' . self::NEW_PASSWORD . 'test2'), $this->fetchRow('user', self::ADMIN_ID)['password']);
        self::assertSame(0, $this->fetchRow('password_reset_token', $token)['active_flag'], 'The links from forgotten password stop working.');

        // Stays logged in
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
    }

    public function testRejectsWrongOldPassword(): void
    {
        $this->loginAsAdmin();
        $before = $this->fetchRow('user', self::ADMIN_ID)['password'];

        $this->submit('not-my-password', self::NEW_PASSWORD, self::NEW_PASSWORD);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.invalid-feedback', 'Bylo zadáno chybné staré heslo!');
        self::assertSame($before, $this->fetchRow('user', self::ADMIN_ID)['password']);
    }

    public function testRejectsMismatch(): void
    {
        $this->loginAsAdmin();
        $before = $this->fetchRow('user', self::ADMIN_ID)['password'];

        $this->submit(self::ADMIN_PASSWORD, self::NEW_PASSWORD, 'other-secret-of-admin');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.invalid-feedback');
        self::assertSame($before, $this->fetchRow('user', self::ADMIN_ID)['password']);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function invalidLengths(): \Generator
    {
        yield 'old password shorter than 4' => ['abc', self::NEW_PASSWORD];
        yield 'new password shorter than 12' => [self::ADMIN_PASSWORD, 'žluťoučký k'];
        yield 'new password over the technical limit' => [self::ADMIN_PASSWORD, str_repeat('a', 201)];
    }

    #[DataProvider('invalidLengths')]
    public function testValidatesLength(string $oldPassword, string $newPassword): void
    {
        $this->loginAsAdmin();
        $before = $this->fetchRow('user', self::ADMIN_ID)['password'];

        $this->submit($oldPassword, $newPassword, $newPassword);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.invalid-feedback');
        self::assertSame($before, $this->fetchRow('user', self::ADMIN_ID)['password']);
    }

    #[DataProvider('validLengths')]
    public function testLongPasswordsAreAccepted(string $newPassword): void
    {
        $this->loginAsAdmin();

        $this->submit(self::ADMIN_PASSWORD, $newPassword, $newPassword);

        $this->assertRedirectsTo('/admin/zmena-hesla');
        $this->client->restart();
        $this->client->request('GET', '/admin/login');
        $this->client->submitForm('Přihlásit', ['_username' => self::ADMIN_EMAIL, '_password' => $newPassword]);
        $this->assertRedirectsTo('/admin');
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function validLengths(): \Generator
    {
        yield 'the minimum' => ['žluťoučký ků'];
        yield 'the technical limit' => [str_repeat('ž', 200)];
    }

    private function submit(string $old, string $new, string $again): void
    {
        $this->client->request('GET', '/admin/zmena-hesla');
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Uložit', [
            'change_password[old_password]' => $old,
            'change_password[new_password][first]' => $new,
            'change_password[new_password][second]' => $again,
        ]);
    }
}
