<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Infrastructure;

use CeskaKruta\Web\Tests\Support\IntegrationTestCase;
use CeskaKruta\Web\Value\Crowns;
use PHPUnit\Framework\Attributes\DataProvider;
use Twig\Environment;

/**
 * A price computed in a template must be the one that is charged (Crowns::round), number_format() alone shows 1 Kč less for
 * some of them since PHP 8.4.
 */
final class DisplayedPriceTest extends IntegrationTestCase
{
    #[DataProvider('templates')]
    public function testDisplayedPriceIsTheChargedOne(string $template): void
    {
        $twig = self::getContainer()->get(Environment::class);
        $template = $twig->createTemplate($template);

        self::assertStringContainsString('58', $template->render(['value' => 25 * 2.3]), '25 Kč/kg × 2.3 kg = 57.49999999999999 as a float');

        $wrong = [];
        foreach (range(1, 400, 3) as $price) {
            foreach (range(1, 60) as $tenths) {
                $value = $price * ($tenths / 10);

                if ((int) preg_replace('/\D|&nbsp;/', '', $template->render(['value' => $value])) !== Crowns::round($value)) {
                    $wrong[] = $price . ' × ' . $tenths / 10;
                }
            }
        }
        self::assertSame([], $wrong);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function templates(): iterable
    {
        yield 'web and mails' => ['{{ value|price|raw }}'];
        yield 'admin' => ["{% import 'admin/_dashboard.html.twig' as dashboard %}{{ dashboard.money(value) }}"];
    }

    public function testEmptyPrice(): void
    {
        self::assertSame('0', self::getContainer()->get(Environment::class)->createTemplate('{{ value|price|raw }}')->render(['value' => null]));
    }
}
