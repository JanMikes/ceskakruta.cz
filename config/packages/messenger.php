<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('framework', [
        'messenger' => [
            'failure_transport' => 'failed',
            'buses' => [
                'command_bus' => [
                    'middleware' => ['doctrine_transaction'],
                ],
            ],
            'transports' => [
                'sync' => 'sync://',
                'failed' => 'doctrine://default?queue_name=failed',
            ],
        ],
    ]);
};
