<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\Tests\Support\OverridesEnv;
use CeskaKruta\Web\Tests\Support\WebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

/**
 * Wrong passwords are limited per user name with address and per address, the same for the shop and the admin.
 */
final class LoginLimitTest extends WebTestCase
{
    use OverridesEnv;

    private const CUSTOMER = ['customer@example.test', 'customer-password'];
    private const ADMIN = ['admin@example.test', 'admin-password'];
    private const PROXY = '172.18.0.2';
    private const MESSAGE = 'Příliš mnoho neúspěšných pokusů o přihlášení, zkuste to prosím znovu za 15 minut.';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setEnv('TRUSTED_PROXIES', 'PRIVATE_SUBNETS');
        $this->client = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreEnv();
        Request::setTrustedProxies([], 0);

        parent::tearDown();
    }

    public function testSixthAttemptInTheShopIsRefusedAlsoWithTheRightPassword(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            self::assertSame('Neplatné přihlašovací údaje.', $this->shopError(self::CUSTOMER[0], 'wrong'));
        }

        self::assertSame(self::MESSAGE, $this->shopError(...self::CUSTOMER));

        // Nobody else is affected: another account from the same address, the same account from another address
        self::assertNull($this->shopError(...self::ADMIN));
        $this->client->restart();
        self::assertNull($this->shopError(...self::CUSTOMER, forwardedFor: '203.0.113.99'));
    }

    public function testSixthAttemptInTheAdminIsRefused(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            self::assertSame('Byly zadány neplatné přihlašovací údaje!', $this->adminError(self::ADMIN[0], 'wrong'));
        }

        self::assertSame(self::MESSAGE, $this->adminError(...self::ADMIN));
        self::assertSame(self::MESSAGE, $this->shopError(...self::ADMIN), 'The limit is common for both sign-ins.');
    }

    public function testSpellingOfTheEmailDoesNotMatter(): void
    {
        foreach (['CUSTOMER@example.test', 'cústomer@example.test', ' customer@example.test', 'Customer@Example.Test', 'customer@example.test'] as $email) {
            $this->shopError($email, 'wrong');
        }

        self::assertSame(self::MESSAGE, $this->shopError(...self::CUSTOMER));
    }

    public function testSuccessfulLoginStartsCountingAgain(): void
    {
        for ($round = 1; $round <= 2; ++$round) {
            for ($i = 1; $i <= 4; ++$i) {
                $this->shopError(self::CUSTOMER[0], 'wrong');
            }

            self::assertNull($this->shopError(...self::CUSTOMER));
            $this->client->restart();
        }
    }

    public function testLimitOfOneAddressForAllUserNames(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            self::assertSame('Neplatné přihlašovací údaje.', $this->shopError(sprintf('user%d@example.test', $i), 'wrong'));
        }

        self::assertSame(self::MESSAGE, $this->shopError(...self::CUSTOMER));
        self::assertNull($this->shopError(...self::CUSTOMER, forwardedFor: '203.0.113.99'));
    }

    public function testSuccessfulLoginsDoNotCountForTheAddress(): void
    {
        for ($i = 1; $i <= 26; ++$i) {
            self::assertNull($this->shopError(...self::CUSTOMER));
            $this->client->restart();
        }
    }

    public function testAddressSentByTheClientItselfIsNotUsed(): void
    {
        // The proxy adds the real address at the end
        for ($i = 1; $i <= 5; ++$i) {
            $this->shopError(self::CUSTOMER[0], 'wrong', forwardedFor: sprintf('192.0.2.%d, 203.0.113.7', $i));
        }

        self::assertSame(self::MESSAGE, $this->shopError(...self::CUSTOMER, forwardedFor: '192.0.2.6, 203.0.113.7'));
    }

    public function testHeaderNotSentByTheProxyIsIgnored(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->shopError(self::CUSTOMER[0], 'wrong', forwardedFor: sprintf('192.0.2.%d', $i), from: '198.51.100.9');
        }

        self::assertSame(self::MESSAGE, $this->shopError(...self::CUSTOMER, forwardedFor: '192.0.2.6', from: '198.51.100.9'));
    }

    private function shopError(string $email, string $password, string $forwardedFor = '203.0.113.7', string $from = self::PROXY): null|string
    {
        return $this->signIn('/prihlaseni', 'form[action="/prihlaseni"]', $email, $password, $forwardedFor, $from);
    }

    private function adminError(string $email, string $password): null|string
    {
        return $this->signIn('/admin/login', 'form[action="/admin/login"]', $email, $password, '203.0.113.7', self::PROXY);
    }

    /**
     * @return null|string the message on the page, null = signed in
     */
    private function signIn(string $page, string $form, string $email, string $password, string $forwardedFor, string $from): null|string
    {
        $this->client->setServerParameters(['REMOTE_ADDR' => $from, 'HTTP_X_FORWARDED_FOR' => $forwardedFor]);
        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter($form)->form(), ['_username' => $email, '_password' => $password]);
        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');

        if (!str_ends_with($location, $page)) {
            return null;
        }

        return trim($this->client->followRedirect()->filter('.alert-danger')->text());
    }
}
