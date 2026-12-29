<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\Exceptions\UserNotRegistered;
use CeskaKruta\Web\Message\WrapMd5Passwords;
use CeskaKruta\Web\Services\Security\PasswordHasher;
use CeskaKruta\Web\Services\Security\UnknownUserTiming;
use CeskaKruta\Web\Services\Security\UserProvider;
use CeskaKruta\Web\Tests\Support\DatabaseHelpers;
use CeskaKruta\Web\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Cookie as ResponseCookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * MD5 passwords are wrapped at sign-in and by a command. Nobody is signed out by it, a changed password still does that.
 */
final class PasswordUpgradeTest extends WebTestCase
{
    use DatabaseHelpers;

    private const int ADMIN = 1;
    private const int CUSTOMER = 2;
    private const string SHOP = 'shop';
    private const string ADMINISTRATION = 'admin';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = self::createClient();
    }

    #[DataProvider('places')]
    public function testSignInWrapsTheMd5AndKeepsAllSessions(string $place, int $userId): void
    {
        $md5 = $this->hash($userId);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $md5);

        $olderSession = $this->sessionWithHash($place, $md5);

        $this->client->getCookieJar()->clear();
        $this->signIn($place);

        $wrapped = $this->hash($userId);
        self::assertStringStartsWith('bcrypt-md5:$2y$', $wrapped);
        $this->assertSignedIn($place);

        $this->useCookies($olderSession);
        $this->assertSignedIn($place);
        $this->assertSignedIn($place);

        // Nothing more to upgrade
        $this->client->getCookieJar()->clear();
        $this->signIn($place);
        self::assertSame($wrapped, $this->hash($userId));
        $this->assertSignedIn($place);
    }

    #[DataProvider('places')]
    public function testCommandKeepsTheSessions(string $place, int $userId): void
    {
        $md5 = $this->hash($userId);
        $this->useCookies($this->sessionWithHash($place, $md5));

        $this->bus()->dispatch(new WrapMd5Passwords());

        self::assertStringStartsWith('bcrypt-md5:$2y$', $this->hash($userId));
        $this->assertSignedIn($place);

        $this->client->getCookieJar()->clear();
        $this->signIn($place);
        $this->assertSignedIn($place);
    }

    /**
     * @return \Generator<string, array{string, int}>
     */
    public static function places(): \Generator
    {
        yield 'shop' => [self::SHOP, self::CUSTOMER];
        yield 'admin' => [self::ADMINISTRATION, self::ADMIN];
    }

    #[DataProvider('formatsInTheSession')]
    public function testChangedPasswordEndsTheOtherSessions(string $format, string $newPassword): void
    {
        $md5 = $this->hash(self::CUSTOMER);
        $hash = match ($format) {
            'md5' => $md5,
            'wrapped' => $this->hasher()->wrapMd5($md5),
            default => $this->hasher()->hash('customer-password'),
        };
        $this->setHash(self::CUSTOMER, $hash);
        $otherSession = $this->sessionWithHash(self::SHOP, $hash);

        $this->client->getCookieJar()->clear();
        $this->signIn(self::SHOP);
        $crawler = $this->client->request('GET', '/uzivatel/zmena-hesla');
        $this->client->submit($crawler->filter('form[name="change_password_form"]')->form(), [
            'change_password_form[current_password]' => 'customer-password',
            'change_password_form[password]' => $newPassword,
        ]);
        self::assertResponseRedirects('/uzivatel/muj-ucet');
        $this->assertSignedIn(self::SHOP);

        $this->useCookies($otherSession);
        $this->assertSignedOut(self::SHOP);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function formatsInTheSession(): \Generator
    {
        yield 'MD5' => ['md5', 'nove-heslo'];
        yield 'wrapped MD5' => ['wrapped', 'nove-heslo'];
        yield 'bcrypt' => ['bcrypt', 'nove-heslo'];
        yield 'the same password again' => ['md5', 'customer-password'];
    }

    public function testPasswordChangedMeanwhileIsNotOverwrittenByTheUpgrade(): void
    {
        $provider = self::getContainer()->get(UserProvider::class);
        $user = $provider->loadUserByIdentifier('customer@example.test');
        $md5 = $user->password;
        $changed = $this->hasher()->hash('nove-heslo');
        $this->setHash(self::CUSTOMER, $changed);

        $provider->upgradePassword($user, $this->hasher()->hash('customer-password'));

        self::assertSame($changed, $this->hash(self::CUSTOMER));
        self::assertSame($md5, $user->password);
    }

    public function testRevokedAdminRoleEndsTheSession(): void
    {
        $this->signIn(self::ADMINISTRATION);
        $this->assertSignedIn(self::ADMINISTRATION);

        $this->connection()->update('"user"', ['is_admin' => 0], ['id' => self::ADMIN]);

        $this->assertSignedOut(self::ADMINISTRATION);
    }

    /**
     * The cookie is signed with the stored hash, so the one from the sign-in that wraps the password has to use the new hash.
     */
    public function testRememberMeCookieOfTheUpgradingSignInWorks(): void
    {
        $rememberMe = $this->rememberMe();
        self::assertStringStartsWith('bcrypt-md5:$2y$', $this->hash(self::ADMIN));

        $this->useCookies([$rememberMe]);
        $this->assertSignedIn(self::ADMINISTRATION);
    }

    public function testChangedPasswordEndsTheRememberMeCookie(): void
    {
        $rememberMe = $this->rememberMe();

        $this->client->request('GET', '/admin/zmena-hesla');
        $this->client->submitForm('Uložit', [
            'change_password[old_password]' => 'admin-password',
            'change_password[new_password][first]' => 'new-secret-of-admin',
            'change_password[new_password][second]' => 'new-secret-of-admin',
        ]);
        $this->assertSignedIn(self::ADMINISTRATION);

        $this->useCookies([$rememberMe]);
        $this->assertSignedOut(self::ADMINISTRATION);
    }

    /**
     * A cookie signed with MD5 can not be verified against the wrapped hash: an admin has to sign in once more.
     */
    public function testCommandEndsRememberMeCookiesFromTheTimeBeforeTheUpgrade(): void
    {
        $user = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier('admin@example.test');
        $handler = self::getContainer()->get('security.authenticator.remember_me_handler.admin');
        $request = Request::create('https://web.test/admin');
        self::getContainer()->get('request_stack')->push($request);
        $handler->createRememberMeCookie($user);
        $cookie = $request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        self::assertInstanceOf(ResponseCookie::class, $cookie);
        $rememberMe = new Cookie('ADMIN_REMEMBERME', (string) $cookie->getValue(), path: '/admin');

        $this->useCookies([$rememberMe]);
        $this->assertSignedIn(self::ADMINISTRATION);

        $this->bus()->dispatch(new WrapMd5Passwords());
        $this->useCookies([$rememberMe]);
        $this->assertSignedOut(self::ADMINISTRATION);
    }

    public function testCommandWrapsAllMd5PasswordsOnce(): void
    {
        $deleted = $this->insert('user', ['email' => 'deleted@example.test', 'password' => md5('test1smazanytest2'), 'active_flag' => 0, 'del_flag' => 1]);
        $bcrypt = $this->insert('user', ['email' => 'bcrypt@example.test', 'password' => $this->hasher()->hash('heslo-123')]);
        $broken = $this->insert('user', ['email' => 'broken@example.test', 'password' => 'x']);
        $before = [$this->hash($bcrypt), $this->hash($broken)];
        $todo = $this->fetchInt('SELECT COUNT(*) FROM "user"') - 2;

        $output = $this->runWrapCommand(['--dry-run' => true]);
        self::assertStringContainsString(sprintf('Passwords: %d MD5, 0 wrapped MD5, 1 bcrypt, 1 other.', $todo), $output);
        self::assertStringContainsString('Dry run, nothing changed.', $output);
        self::assertSame(md5('test1smazanytest2'), $this->hash($deleted));

        $output = $this->runWrapCommand([]);
        self::assertStringContainsString(sprintf("Done: %d wrapped, 0 changed by their owners meanwhile.\nPasswords: 0 MD5, %d wrapped MD5, 1 bcrypt, 1 other.\n", $todo, $todo), $output);
        self::assertStringNotContainsString('@', $output);
        self::assertStringNotContainsString('$2y$', $output);
        self::assertTrue($this->hasher()->verify($this->hash($deleted), 'smazany'));
        self::assertSame($before, [$this->hash($bcrypt), $this->hash($broken)]);

        $wrapped = $this->hash($deleted);
        self::assertStringContainsString('Done: 0 wrapped', $this->runWrapCommand([]));
        self::assertSame($wrapped, $this->hash($deleted));
    }

    public function testCommandContinuesInBatches(): void
    {
        for ($i = 1; $i <= 45; ++$i) {
            $this->insert('user', ['email' => sprintf('user%d@example.test', $i), 'password' => md5('test1' . $i . 'test2')]);
        }
        $todo = $this->fetchInt('SELECT COUNT(*) FROM "user"');

        $output = $this->runWrapCommand([]);

        self::assertStringContainsString(sprintf("\n20 of %d\n40 of %d\n%d of %d\nDone: %d wrapped", $todo, $todo, $todo, $todo, $todo), $output);
        self::assertTrue($this->hasher()->verify($this->hash($this->lastInsertedId('user')), '45'));
    }

    public function testUnknownUserTakesTheTimeOfAVerification(): void
    {
        $hasher = new PasswordHasher('', '', 10);
        $start = hrtime(true);
        $hasher->takeTimeOfVerification();
        $oneHash = hrtime(true) - $start;

        $previous = new UserNotRegistered();
        $event = new LoginFailureEvent(new BadCredentialsException(previous: $previous), self::createStub(AuthenticatorInterface::class), new Request(), null, 'main');
        $start = hrtime(true);
        (new UnknownUserTiming($hasher))->onLoginFailure($event);

        self::assertGreaterThan($oneHash / 5, hrtime(true) - $start);

        foreach (['main', 'admin'] as $firewall) {
            $dispatcher = self::getContainer()->get('security.event_dispatcher.' . $firewall);
            self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
            $listeners = array_map(static fn (mixed $listener): mixed => is_array($listener) && is_object($listener[0]) ? $listener[0]::class : null, $dispatcher->getListeners(LoginFailureEvent::class));
            self::assertContains(UnknownUserTiming::class, $listeners);
        }
    }

    /**
     * @param array<string, bool> $input
     */
    private function runWrapCommand(array $input): string
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('app:passwords:wrap-md5'));
        self::assertSame(0, $tester->execute($input));

        return $tester->getDisplay(true);
    }

    private function signIn(string $place, bool $rememberMe = false): void
    {
        [$page, $email, $password] = $place === self::SHOP
            ? ['/prihlaseni', 'customer@example.test', 'customer-password']
            : ['/admin/login', 'admin@example.test', 'admin-password'];
        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();

        $form = $crawler->filter(sprintf('form[action="%s"]', $page))->form();
        $this->client->request('POST', $page, ['_username' => $email, '_password' => $password] + ($rememberMe ? ['_remember_me' => '1'] : []) + $form->getPhpValues());
        self::assertResponseRedirects();
    }

    /**
     * Cookies of a session that holds the given hash, as if the user had signed in when it was stored.
     *
     * @return list<Cookie>
     */
    private function sessionWithHash(string $place, string $hash): array
    {
        $user = self::getContainer()->get(UserProvider::class)
            ->loadUserByIdentifier($place === self::SHOP ? 'customer@example.test' : 'admin@example.test');
        self::assertSame($hash, $user->password);

        $this->client->getCookieJar()->clear();
        $this->client->loginUser($user, $place === self::SHOP ? 'main' : 'admin');

        return array_values($this->client->getCookieJar()->all());
    }

    /**
     * @param list<Cookie> $cookies
     */
    private function useCookies(array $cookies): void
    {
        $this->client->getCookieJar()->clear();
        foreach ($cookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
    }

    private function rememberMe(): Cookie
    {
        $this->signIn(self::ADMINISTRATION, rememberMe: true);
        $cookie = $this->client->getCookieJar()->get('ADMIN_REMEMBERME', '/admin');
        self::assertInstanceOf(Cookie::class, $cookie);

        return $cookie;
    }

    private function assertSignedIn(string $place): void
    {
        $this->client->request('GET', $place === self::SHOP ? '/uzivatel/muj-ucet' : '/admin');
        self::assertResponseIsSuccessful();
    }

    private function assertSignedOut(string $place): void
    {
        $this->client->request('GET', $place === self::SHOP ? '/uzivatel/muj-ucet' : '/admin');
        self::assertResponseRedirects();
        self::assertStringEndsWith($place === self::SHOP ? '/prihlaseni' : '/admin/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function hash(int $userId): string
    {
        $hash = $this->fetchRow('user', $userId)['password'];
        self::assertIsString($hash);

        return $hash;
    }

    private function setHash(int $userId, string $hash): void
    {
        $this->connection()->update('"user"', ['password' => $hash], ['id' => $userId]);
    }

    private function hasher(): PasswordHasher
    {
        return self::getContainer()->get(PasswordHasher::class);
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }
}
