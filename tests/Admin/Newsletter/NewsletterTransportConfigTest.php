<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Tests\Admin\Newsletter;

use CeskaKruta\Web\Tests\Support\ChosenTransports;
use CeskaKruta\Web\Tests\Support\IntegrationTestCase;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Transports;

/**
 * PLAN §3.8: mailer transport `newsletter` = env MAILER_NEWSLETTER_DSN, separate from the other mails. Nothing is sent here.
 */
final class NewsletterTransportConfigTest extends IntegrationTestCase
{
    /** @var array{env: mixed, server: mixed}|null */
    private null|array $original = null;

    protected function tearDown(): void
    {
        if ($this->original !== null) {
            if ($this->original['env'] === null) {
                unset($_ENV['MAILER_NEWSLETTER_DSN']);
            } else {
                $_ENV['MAILER_NEWSLETTER_DSN'] = $this->original['env'];
            }

            if ($this->original['server'] === null) {
                unset($_SERVER['MAILER_NEWSLETTER_DSN']);
            } else {
                $_SERVER['MAILER_NEWSLETTER_DSN'] = $this->original['server'];
            }

            $this->original = null;
        }

        parent::tearDown();
    }

    public function testNewsletterHasItsOwnTransport(): void
    {
        $this->original = ['env' => $_ENV['MAILER_NEWSLETTER_DSN'] ?? null, 'server' => $_SERVER['MAILER_NEWSLETTER_DSN'] ?? null];
        $_ENV['MAILER_NEWSLETTER_DSN'] = 'smtp://newsletter.test:2525';
        $_SERVER['MAILER_NEWSLETTER_DSN'] = 'smtp://newsletter.test:2525';

        self::ensureKernelShutdown();
        self::bootKernel();

        /** @var object $transports */
        $transports = self::getContainer()->get('mailer.transports');
        self::assertInstanceOf(ChosenTransports::class, $transports);

        $property = new \ReflectionProperty(Transports::class, 'transports');
        $configured = $property->getValue($transports->inner);
        self::assertIsArray($configured);

        self::assertArrayHasKey('newsletter', $configured, 'Mailer transport "newsletter" is not configured.');
        self::assertInstanceOf(SmtpTransport::class, $configured['newsletter']);
        self::assertSame('smtp://newsletter.test:2525', (string) $configured['newsletter']);

        // The other transports stay as they are
        self::assertInstanceOf(NullTransport::class, $configured['main'] ?? null);
        self::assertInstanceOf(NullTransport::class, $configured['orders'] ?? null);
    }
}
