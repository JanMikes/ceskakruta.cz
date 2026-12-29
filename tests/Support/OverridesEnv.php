<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Support;

/**
 * Env variables for one test, set them before the kernel boots and call restoreEnv() in tearDown().
 */
trait OverridesEnv
{
    /** @var array<string, array{mixed, mixed}> */
    private array $originalEnv = [];

    private function setEnv(string $name, string $value): void
    {
        $this->originalEnv[$name] ??= [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    private function restoreEnv(): void
    {
        foreach ($this->originalEnv as $name => [$env, $server]) {
            $_ENV[$name] = $env;
            $_SERVER[$name] = $server;
        }

        $this->originalEnv = [];
    }
}
