<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\Tests\Support\OverridesEnv;
use CeskaKruta\Web\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * Behind the reverse proxy: liveness, trusted hosts and proxies from env, input that PostgreSQL can not store.
 */
final class HttpEnvironmentTest extends WebTestCase
{
    use OverridesEnv;

    protected function tearDown(): void
    {
        $this->restoreEnv();
        Request::setTrustedHosts([]);
        Request::setTrustedProxies([], 0);

        parent::tearDown();
    }

    public function testLivenessNeedsNoDatabaseAndStartsNoSession(): void
    {
        $this->setEnv('DATABASE_URL', 'postgresql://nobody:x@127.0.0.1:1/none_test?serverVersion=19');
        $client = self::createClient();
        // A visitor's old cookie must not make it look for the session either
        $client->getCookieJar()->set(new Cookie('MOCKSESSID', 'stale'));

        $client->request('GET', '/-/health-check/liveness');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('OK', $client->getResponse()->getContent());
        self::assertFalse($client->getResponse()->headers->has('Set-Cookie'));
        self::assertFalse($client->getRequest()->getSession()->isStarted());
    }

    #[DataProvider('hosts')]
    public function testTrustedHosts(string $trustedHosts, string $host, int $status): void
    {
        $this->setEnv('TRUSTED_HOSTS', $trustedHosts);
        $client = self::createClient(server: ['HTTP_HOST' => $host]);

        $client->request('GET', '/-/health-check/liveness');

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return \Generator<string, array{string, string, int}>
     */
    public static function hosts(): \Generator
    {
        $pattern = '^(ceskakruta\.thedevs\.cz|localhost|(10|172|192)\.[0-9.]+)$';

        yield 'the web' => [$pattern, 'ceskakruta.thedevs.cz', 200];
        yield 'health check of Docker' => [$pattern, 'localhost', 200];
        yield 'health check of the proxy' => [$pattern, '172.18.0.5', 200];
        yield 'foreign host' => [$pattern, 'evil.example', 400];
        yield 'similar host' => [$pattern, 'ceskakruta.thedevs.cz.evil.example', 400];
        yield 'not set' => ['', 'anything.example', 200];
    }

    /**
     * The layout needs a session (cart), which does not exist yet when these requests are refused.
     */
    #[DataProvider('refusedRequests')]
    public function testRefusedRequestHasAnErrorPageInProduction(string $host, string $uri): void
    {
        $this->setEnv('TRUSTED_HOSTS', '^web\.test$');
        $client = self::createClient(['debug' => false], ['HTTP_HOST' => $host]);

        $client->request('GET', $uri);

        self::assertResponseStatusCodeSame(400);
        self::assertSelectorTextSame('h1', 'Neplatný požadavek');
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function refusedRequests(): \Generator
    {
        yield 'foreign host' => ['evil.example', '/'];
        yield 'invalid UTF-8' => ['web.test', '/?a=%C3%28'];
    }

    public function testTrustedProxyGivesAddressAndSchemeButNotTheHost(): void
    {
        $this->setEnv('TRUSTED_PROXIES', 'PRIVATE_SUBNETS');
        $request = $this->forwardedRequest('172.18.0.2');

        self::assertSame('203.0.113.7', $request->getClientIp());
        self::assertTrue($request->isSecure());
        self::assertSame('web.test', $request->getHost());
    }

    public function testForwardedHeadersOfAnybodyElseAreIgnored(): void
    {
        $this->setEnv('TRUSTED_PROXIES', 'PRIVATE_SUBNETS');
        $request = $this->forwardedRequest('198.51.100.9');

        self::assertSame('198.51.100.9', $request->getClientIp());
        self::assertFalse($request->isSecure());
        self::assertSame('web.test', $request->getHost());
    }

    /**
     * Browsers without the header Sec-Fetch-Site: a form is accepted by the address of its page, which is https outside the proxy.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('originsOfForms')]
    public function testOriginOfAFormBehindTheProxy(array $headers, bool $isAccepted): void
    {
        $this->setEnv('TRUSTED_PROXIES', 'PRIVATE_SUBNETS');
        $client = self::createClient(server: ['HTTP_HOST' => 'web.test', 'REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7']);

        $client->request('POST', '/vyprazdnit-kosik', ['_token' => 'csrf-token'], server: $headers);

        self::assertResponseRedirects();
        self::assertStringEndsWith('/nakupni-kosik', (string) $client->getResponse()->headers->get('Location'));
        $session = $client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        self::assertSame($isAccepted, $session->getFlashBag()->peek('danger') === []);
    }

    /**
     * @return \Generator<string, array{array<string, string>, bool}>
     */
    public static function originsOfForms(): \Generator
    {
        yield 'our page' => [['HTTP_ORIGIN' => 'https://web.test'], true];
        yield 'our page in the referrer' => [['HTTP_REFERER' => 'https://web.test/nakupni-kosik'], true];
        yield 'page of another web' => [['HTTP_ORIGIN' => 'https://other.test'], false];
        yield 'unknown' => [[], false];
    }

    #[DataProvider('unstorableRequests')]
    public function testUnstorableInputIsRefusedWithoutAnError(string $method, string $uri, string $value, int $status): void
    {
        $client = self::createClient();

        $client->request($method, $uri, ['search' => ['nested' => $value]]);

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return \Generator<string, array{string, string, string, int}>
     */
    public static function unstorableRequests(): \Generator
    {
        yield 'invalid UTF-8 in the query' => ['GET', '/', "\xC3\x28", 400];
        yield 'NUL byte in the form' => ['POST', '/prihlaseni', "a\0b", 400];
        yield 'NUL byte in the path' => ['GET', '/obnoveni-hesla/a%00b', '', 400];
        yield 'invalid UTF-8 in the path' => ['GET', '/obnoveni-hesla/a%FFb', '', 400];
        yield 'id over the range of the column' => ['GET', '/recept/99999999999', '', 404];
        yield 'ordinary Czech text' => ['GET', '/', 'Příliš žluťoučký kůň', 200];
    }

    private function forwardedRequest(string $from): Request
    {
        $client = self::createClient(server: ['HTTP_HOST' => 'web.test', 'REMOTE_ADDR' => $from]);
        $client->request('GET', '/-/health-check/liveness', server: [
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ]);

        return $client->getRequest();
    }
}
