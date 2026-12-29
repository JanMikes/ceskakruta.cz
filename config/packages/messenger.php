<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('framework', [
        'messenger' => [
            'failure_transport' => 'failed',
            'default_bus' => 'command_bus',
            'buses' => [
                'command_bus' => [
                    'middleware' => ['doctrine_transaction'],
                ],
                // For handlers that dispatch many commands, each in its own transaction. Without the default middleware:
                // `dispatch_after_current_bus` is one service for all buses, it would hold the mails until the end of the batch.
                'batch_bus' => [
                    'default_middleware' => false,
                    'middleware' => ['handle_message'],
                ],
            ],
            'transports' => [
                'sync' => 'sync://',
                'failed' => 'doctrine://default?queue_name=failed',
            ],
        ],
    ]);
};
