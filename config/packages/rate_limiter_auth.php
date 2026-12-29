<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Http\RateLimiter\DefaultLoginRateLimiter;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Limits of sign-in. The state is in the pool `cache.rate_limiter` (files in the container, so a deploy resets it).
 */
return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('framework', [
        'rate_limiter' => [
            // Wrong passwords for one user name from one address
            'login_user' => ['policy' => 'sliding_window', 'limit' => 5, 'interval' => '15 minutes'],
            // Wrong passwords from one address for all user names, higher because a household or an office shares it
            'login_address' => ['policy' => 'sliding_window', 'limit' => 25, 'interval' => '15 minutes'],
        ],
    ]);

    // One for both firewalls: the shop and the admin check the same accounts
    $containerConfigurator->services()
        ->set('app.login_rate_limiter', DefaultLoginRateLimiter::class)
        ->args([
            '$globalFactory' => service('limiter.login_address'),
            '$localFactory' => service('limiter.login_user'),
            '$secret' => '%kernel.secret%',
        ]);
};
