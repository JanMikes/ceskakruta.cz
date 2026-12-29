<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * How many times a form of the shop can be sent per hour, see FormLimits. One address can be a whole office or a mobile
 * operator, so its limits are much higher than what one customer needs.
 */
return static function (ContainerConfigurator $containerConfigurator): void {
    $limiters = [];
    foreach ([
        // form => [from one address, for one e-mail]
        'order' => [40, 15],
        'registration' => [15, 5],
        'newsletter' => [20, 5],
        'ares' => [30, 20],
    ] as $form => [$perAddress, $perEmail]) {
        $limiters[$form . '_address'] = ['policy' => 'sliding_window', 'limit' => $perAddress, 'interval' => '1 hour'];
        $limiters[$form . '_email'] = ['policy' => 'sliding_window', 'limit' => $perEmail, 'interval' => '1 hour'];
    }

    $containerConfigurator->extension('framework', ['rate_limiter' => $limiters]);
};
