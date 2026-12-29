<?php

declare(strict_types=1);

use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routingConfigurator): void {
    $routingConfigurator->import(__DIR__ . '/../src/Controller', 'attribute');

    $routingConfigurator->add('logout', '/logout')
        ->methods(['POST']);

    $routingConfigurator->add('admin_logout', '/admin/logout')
        ->methods(['POST']);

    // Opened address, e.g. an old link: the page with the button
    $routingConfigurator->add('logout_opened', '/logout')
        ->controller([RedirectController::class, 'redirectAction'])
        ->defaults(['route' => 'user_my_account'])
        ->methods(['GET']);

    $routingConfigurator->add('admin_logout_opened', '/admin/logout')
        ->controller([RedirectController::class, 'redirectAction'])
        ->defaults(['route' => 'admin_dashboard'])
        ->methods(['GET']);
};
