<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use function Symfony\Component\DependencyInjection\Loader\Configurator\env;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->parameters()->set('boxxi_api_url_fallback', 'https://boxxi.invalid');

    $containerConfigurator->extension('framework', [
        'secret' => '%env(APP_SECRET)%',
        'http_method_override' => false,
        // Checked by the origin of the request (Sec-Fetch-Site, Origin or Referer), so a form does not need a session
        'csrf_protection' => ['stateless_token_ids' => ['submit', 'logout', 'authenticate']],
        'form' => ['csrf_protection' => ['token_id' => 'submit', 'field_attr' => []]],
        'session' => [
            'cookie_secure' => 'auto',
            'cookie_samesite' => 'lax',
            'storage_factory_id' => 'session.storage.factory.native',
            // Table `sessions`, survives a deploy; 30 days = also the time to live of the rows
            'handler_id' => PdoSessionHandler::class,
            'gc_maxlifetime' => 30 * 86400,
        ],
        'php_errors' => [
            'log' => true,
        ],
        'property_info' => [
            'with_constructor_extractor' => true,
        ],
        // Not x-forwarded-host / -prefix: the proxy keeps the Host header and anybody can send these two
        'trusted_headers' => ['x-forwarded-for', 'x-forwarded-proto', 'x-forwarded-port'],
        'trusted_proxies' => env('TRUSTED_PROXIES'),
        // One regular expression, empty = every host
        'trusted_hosts' => [env('TRUSTED_HOSTS')],
        'fragments' => [
            'path' => '_fragments'
        ],
        'http_client' => [
            'scoped_clients' => [
                'coolbalik.client' => [
                    // The client can not be created without an address, .invalid never resolves (and BoxxiShipments sends nothing then)
                    'base_uri' => '%env(default:boxxi_api_url_fallback:BOXXI_API_URL)%',
                    'headers' => [
                        'x-api-key' => env('COOLBALIK_TOKEN'),
                        'accept' => 'application/json',
                    ],
                ],
            ],
        ],
    ]);
};
