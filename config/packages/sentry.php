<?php

declare(strict_types=1);

use CeskaKruta\Web\Services\Sentry\RemovePasswordResetToken;
use Monolog\Level;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use function Symfony\Component\DependencyInjection\Loader\Configurator\env;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('sentry', [
        'dsn' => env('SENTRY_DSN'),
        'register_error_listener' => false,
        'register_error_handler' => false,
        'tracing' => [
            'enabled' => true,
        ],
        'messenger' => [
            'enabled' => true,
            'capture_soft_fails' => true,
        ],
        'options' => [
            'environment' => '%env(default:kernel.environment:SENTRY_ENVIRONMENT)%',
            // Successor of send_default_pii: the user, request headers and body as before. Not the things added in SDK 5
            // (response bodies, query parameters of SQL, …), they would send customer data that was never sent before.
            'data_collection' => [
                'user_info' => true,
                'cookies' => ['mode' => 'off'],
                'http_bodies' => ['incomingRequest'],
                'gen_ai' => ['inputs' => false, 'outputs' => false],
                'database_query_data' => false,
                'queues' => false,
            ],
            'ignore_exceptions' => [
                AccessDeniedException::class,
                // Bots: foreign Host header, invalid characters
                BadRequestHttpException::class,
                NotFoundHttpException::class,
            ],
            'traces_sample_rate' => env('SENTRY_TRACES_SAMPLE_RATE')->float(),
            'profiles_sample_rate' => env('SENTRY_PROFILES_SAMPLE_RATE')->float(),
            'before_send' => RemovePasswordResetToken::class,
            'before_send_transaction' => RemovePasswordResetToken::class,
        ],
    ]);

    // Monolog handlers `sentry_messages` and `sentry_exceptions` (dev/monolog.php, prod/monolog.php): every record goes to
    // exactly one of them, depending on whether it has an exception in the context
    $services = $containerConfigurator->services();
    $services->set(LogToSentryIssueHandler::class)->args([Level::Warning, true, true]);
    $services->set(ExceptionToSentryIssueHandler::class)->args([Level::Warning]);
};
