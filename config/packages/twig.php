<?php

declare(strict_types=1);

use CeskaKruta\Web\Services\Cart\CartService;
use CeskaKruta\Web\Services\ContentService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\env;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('twig', [
        // Only templates are compiled by the cache warmup, not the images and styles of the paths below
        'file_name_pattern' => '*.twig',
        'form_themes' => ['bootstrap_5_layout.html.twig'],
        'globals' => [
            'cart' => '@' . CartService::class,
            'web_url' => env('DEFAULT_URI'),
            'tracking_enabled' => env('TRACKING_ENABLED')->bool(),
            'content' => '@' . ContentService::class,
        ],
        'date' => [
            'timezone' => 'Europe/Prague',
        ],
        'paths' => [
            '%kernel.project_dir%/public/img' => 'images',
            '%kernel.project_dir%/public/css' => 'styles',
        ],
    ]);
};
