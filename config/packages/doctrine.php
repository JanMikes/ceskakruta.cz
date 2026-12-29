<?php

declare(strict_types=1);

use CeskaKruta\Web\Doctrine\PackagesAmountsDoctrineType;
use Ramsey\Uuid\Doctrine\UuidType;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('doctrine', [
        'dbal' => [
            'url' => '%env(resolve:DATABASE_URL)%',
            // Only the tables of ORM entities (+ the one of Doctrine Migrations): the other tables have no entity and
            // `doctrine:migrations:diff` would want to drop them
            'schema_filter' => '~^(recurring_order(_item|_extra_item|_skip)?|doctrine_migration_versions)$~',
            'types' => [
                UuidType::NAME => UuidType::class,
                PackagesAmountsDoctrineType::NAME => PackagesAmountsDoctrineType::class,
            ]
        ],
        'orm' => [
            'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
            'auto_mapping' => true,
            'mappings' => [
                'WBoost' => [
                    'type' => 'attribute',
                    'dir' => '%kernel.project_dir%/src/Entity',
                    'prefix' => 'CeskaKruta\\Web\\Entity',
                ],
            ],
        ],
    ]);
};
