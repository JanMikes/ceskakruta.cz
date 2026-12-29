<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    // Used by the rate limiters, requests at the same moment are then counted exactly. Files, like the state of the limiters
    $containerConfigurator->extension('framework', ['lock' => 'flock']);
};
