<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\Exceptions\BoxxiRequestFailed;
use CeskaKruta\Web\Exceptions\PohodaRequestFailed;
use CeskaKruta\Web\Services\Boxxi\BoxxiShipments;
use CeskaKruta\Web\Services\CoolBalikDelivery;
use CeskaKruta\Web\Services\Pohoda\PohodaClient;
use CeskaKruta\Web\Tests\Support\HttpMock;
use CeskaKruta\Web\Tests\Support\IntegrationTestCase;
use CeskaKruta\Web\Tests\Support\OverridesEnv;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Staging has empty settings of Boxxi and Pohoda: a handled result, never a request.
 */
final class MissingIntegrationSettingsTest extends IntegrationTestCase
{
    use OverridesEnv;

    protected function tearDown(): void
    {
        self::assertSame([], HttpMock::requests());
        $this->restoreEnv();

        parent::tearDown();
    }

    #[DataProvider('emptyBoxxi')]
    public function testBoxxiShipmentFails(string $token, string $url): void
    {
        $this->setBoxxi($token, $url);

        $this->expectException(BoxxiRequestFailed::class);

        self::getContainer()->get(BoxxiShipments::class)->create([]);
    }

    #[DataProvider('emptyBoxxi')]
    public function testCoolBalikDeliversNowhere(string $token, string $url): void
    {
        $this->setBoxxi($token, $url);

        self::assertFalse(self::getContainer()->get(CoolBalikDelivery::class)->canDeliverToPostalCode('60200'));
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function emptyBoxxi(): \Generator
    {
        yield 'no token' => ['', 'https://api.boxxi-logistics.cz'];
        yield 'no address' => ['token', ''];
        yield 'nothing' => ['', ''];
    }

    #[DataProvider('emptyPohoda')]
    public function testPohodaRequestFails(string $url, string $authorization): void
    {
        $this->setEnv('POHODA_URL', $url);
        $this->setEnv('POHODA_AUTHORIZATION', $authorization);

        $this->expectException(PohodaRequestFailed::class);

        self::getContainer()->get(PohodaClient::class)->sendOrder('<x/>');
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function emptyPohoda(): \Generator
    {
        yield 'no address' => ['', 'auth'];
        yield 'no authorization' => ['http://pohoda.test/xml', ''];
    }

    private function setBoxxi(string $token, string $url): void
    {
        $this->setEnv('COOLBALIK_TOKEN', $token);
        $this->setEnv('BOXXI_API_URL', $url);
    }
}
