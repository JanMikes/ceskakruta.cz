<?php

declare(strict_types=1);

use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('monolog', [
        'handlers' => [
            'main' => [
                'type' => 'fingers_crossed',
                'action_level' => 'warning',
                'handler' => 'nested',
                'excluded_http_codes' => [404, 405],
                'buffer_size' => 50,
                'channels' => ['!partner_api', '!http_client'],
            ],
            // Outgoing requests, written as they come: partner_api = what we sent to Boxxi and Pohoda and what they answered
            // (LoggedApiRequest), http_client = one line per request, also of ARES. Info records, so none gets to Sentry.
            'outgoing_requests' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['partner_api', 'http_client'],
                'formatter' => 'monolog.formatter.json',
            ],
            'nested' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'debug',
                'formatter' => 'monolog.formatter.json',
            ],
            'console' => [
                'type' => 'console',
                'process_psr_3_messages' => false,
                'channels' => ['!event', '!doctrine'],
            ],
            'sentry_messages' => ['type' => 'service', 'id' => LogToSentryIssueHandler::class],
            'sentry_exceptions' => ['type' => 'service', 'id' => ExceptionToSentryIssueHandler::class],
        ],
    ]);
};
