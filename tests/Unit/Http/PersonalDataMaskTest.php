<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Unit\Http;

use CeskaKruta\Web\Services\Http\PersonalDataMask;
use PHPUnit\Framework\TestCase;

final class PersonalDataMaskTest extends TestCase
{
    public function testPohodaOrder(): void
    {
        $xml = (string) file_get_contents(__DIR__ . '/../../fixtures/pohoda/order-WEB5902.xml');
        $document = new \DOMDocument();
        self::assertNotSame('', $xml);
        self::assertTrue($document->loadXML($xml));

        $masked = PersonalDataMask::apply($xml);

        self::assertStringContainsString('WEB5902', $masked);
        self::assertStringContainsString('numberRequested', $masked);
        foreach (['company', 'name', 'street', 'phone', 'email'] as $element) {
            foreach ($document->getElementsByTagNameNS('http://www.stormware.cz/schema/version_2/type.xsd', $element) as $node) {
                if ($node->textContent !== '') {
                    self::assertStringNotContainsString('>' . $node->textContent . '<', $masked);
                }
            }
        }
    }

    public function testReasonOfPohodaStaysReadable(): void
    {
        $masked = PersonalDataMask::apply((string) file_get_contents(__DIR__ . '/../../fixtures/pohoda/responses/order-refused.xml'));

        self::assertStringContainsString('<rdc:note>Číselná řada nenalezena</rdc:note>', $masked);
    }

    public function testOtherText(): void
    {
        self::assertSame('Bad Gateway', PersonalDataMask::apply('Bad Gateway'));
        self::assertSame('', PersonalDataMask::apply(''));
        self::assertTrue(mb_check_encoding(PersonalDataMask::apply("P\xF8\xEDli\xB9"), 'UTF-8'));
    }
}
