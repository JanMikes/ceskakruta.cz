<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\env;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('framework', [
        'mailer' => [
            'transports' => [
                'main' => env('MAILER_DSN'),
                'orders' => env('MAILER_ORDERS_DSN'),
                // Newsletter (header X-Transport: newsletter)
                'newsletter' => env('MAILER_NEWSLETTER_DSN'),
            ],
        ],
    ]);
};
