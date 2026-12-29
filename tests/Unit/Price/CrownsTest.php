<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Unit\Price;

use CeskaKruta\Web\Value\Crowns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CrownsTest extends TestCase
{
    /**
     * @return iterable<string, array{float|int, int}>
     */
    public static function amounts(): iterable
    {
        yield 'half stored below .5 (57.49999999999999)' => [50 * 1.15, 58];
        yield 'half stored below .5 with a discount' => [50 * (100 - 71) / 100 * 1.0, 15];
        yield 'exact half' => [2.5, 3];
        yield 'negative half' => [-2.5, -3];
        yield 'really below a half' => [57.4999, 57];
        yield 'integer' => [289, 289];
    }

    #[DataProvider('amounts')]
    public function testRoundsHalvesUpLikePhp82(float|int $amount, int $expected): void
    {
        self::assertSame($expected, Crowns::round($amount));
    }
}
