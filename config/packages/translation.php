<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('framework', [
        'default_locale' => 'cs',
        'enabled_locales' => ['cs'],
        'set_content_language_from_locale' => false,
        'set_locale_from_accept_language' => false,
    ]);
};
