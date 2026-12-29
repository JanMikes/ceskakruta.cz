<?php

declare(strict_types=1);

use CeskaKruta\Web\Services\Security\AdminUserChecker;
use CeskaKruta\Web\Services\Security\PasswordHasher;
use CeskaKruta\Web\Services\Security\UserProvider;
use CeskaKruta\Web\Value\User;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('security', [
        'providers' => [
            'dbal_provider' => ['id' => UserProvider::class],
        ],
        'password_hashers' => [
            User::class => ['id' => PasswordHasher::class],
        ],
        'firewalls' => [
            // Called by the proxy and Docker: no session, no user, no database
            'health_check' => [
                'pattern' => '^/-/health-check/',
                'security' => false,
            ],
            'dev' => [
                'pattern' => '^/(_(profiler|wdt)|css|img|js|build|fonts|vendor)/',
                'security' => false,
            ],
            // Must be declared before `main`, whose pattern matches everything (docs/admin/PLAN.md §3.2)
            'admin' => [
                'pattern' => '^/admin',
                'provider' => 'dbal_provider',
                'user_checker' => AdminUserChecker::class,
                'login_throttling' => ['limiter' => 'app.login_rate_limiter'],
                'form_login' => [
                    'login_path' => 'admin_login',
                    'check_path' => 'admin_login',
                    'default_target_path' => '/admin',
                    'enable_csrf' => true,
                ],
                // Checkbox "Trvalé přihlášení" of the old admin, 14 days
                'remember_me' => [
                    'secret' => '%kernel.secret%',
                    'name' => 'ADMIN_REMEMBERME',
                    'lifetime' => 14 * 86400,
                    'path' => '/admin',
                ],
                'logout' => [
                    'path' => 'admin_logout',
                    'enable_csrf' => true,
                    'target' => 'admin_login',
                ],
            ],
            'main' => [
                'pattern' => '^/',
                'provider' => 'dbal_provider',
                'login_throttling' => ['limiter' => 'app.login_rate_limiter'],
                'form_login' => [
                    'login_path' => 'login',
                    'check_path' => 'login',
                    'default_target_path' => '/uzivatel/muj-ucet',
                    'enable_csrf' => true,
                ],
                'logout' => [
                    'path' => 'logout',
                    'enable_csrf' => true,
                    'target' => '/',
                ],
            ],
        ],
        // First match wins — the admin rules must come before the catch-all public rule below
        'access_control' => [
            ['path' => '^/admin/login$', 'roles' => [AuthenticatedVoter::PUBLIC_ACCESS]],
            ['path' => '^/admin', 'roles' => ['ROLE_ADMIN']],
            ['path' => '^/(uzivatel)', 'roles' => [AuthenticatedVoter::IS_AUTHENTICATED_FULLY]],
            ['path' => '^/', 'roles' => [AuthenticatedVoter::PUBLIC_ACCESS]],
        ],
    ]);
};
