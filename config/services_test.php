<?php

declare(strict_types=1);

use CeskaKruta\Web\Tests\Support\ChosenTransports;
use CeskaKruta\Web\Tests\Support\HttpMock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $configurator): void {
    $configurator->parameters()->set('uploads_dir', '%kernel.project_dir%/var/test-uploads');

    // The lowest one, tests sign in many times
    $configurator->parameters()->set('password_hash_cost', 4);

    $services = $configurator->services();

    // Used as framework.http_client.mock_response_factory (config/packages/test/framework.php)
    $services->set(HttpMock::class);

    $services->set(ChosenTransports::class)
        ->decorate('mailer.transports')
        ->args([service('.inner')]);
};
