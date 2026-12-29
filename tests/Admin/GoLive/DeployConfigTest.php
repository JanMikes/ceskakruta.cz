<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\GoLive;

use PHPUnit\Framework\TestCase;

/**
 * PLAN §3.9: user uploads live in `public/upload/` (a volume in production): never in git, never in the Docker image.
 */
final class DeployConfigTest extends TestCase
{
    public function testUploadsDirIsExcludedFromGitAndDockerImage(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (['.gitignore', '.dockerignore'] as $file) {
            $content = file_get_contents($root . '/' . $file);
            self::assertIsString($content);
            self::assertMatchesRegularExpression('~^/?public/upload/?\s*$~m', $content, $file . ' must contain public/upload/');
        }
    }
}
