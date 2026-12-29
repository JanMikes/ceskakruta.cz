<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Support;

use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * State of all rate limiters in the test environment, every test starts with an empty one (WebTestCase).
 *
 * Static on purpose: the test client reboots the kernel between requests.
 */
final class RateLimiterCache
{
    private static null|ArrayAdapter $pool = null;

    public static function pool(): ArrayAdapter
    {
        return self::$pool ??= new ArrayAdapter();
    }

    public static function reset(): void
    {
        self::$pool = null;
    }
}
