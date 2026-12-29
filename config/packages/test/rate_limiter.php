<?php

declare(strict_types=1);

use CeskaKruta\Web\Tests\Support\RateLimiterCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    // Replaces the pool of the framework: files would be shared with the previous tests and with tests running in parallel
    $containerConfigurator->services()
        ->set('cache.rate_limiter', ArrayAdapter::class)
        ->factory([RateLimiterCache::class, 'pool']);
};
