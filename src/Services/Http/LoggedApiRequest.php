<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Http;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends a request to an API of a partner and logs what was sent and what was answered. The channel `partner_api` is written
 * to the output of the container at once (config/packages/prod/monolog.php) and never to Sentry.
 *
 * Headers are not logged, they contain the keys. Contact data are masked, see PersonalDataMask.
 */
#[WithMonologChannel('partner_api')]
readonly final class LoggedApiRequest
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @param bool $logContent false = only the size of a successful response
     *
     * @throws ExceptionInterface transport error or other status than 2xx
     */
    public function send(HttpClientInterface $client, string $partner, string $method, string $url, array $options = [], bool $logContent = true): string
    {
        $body = $options['body'] ?? null;
        $context = [
            'partner' => $partner,
            'request_id' => bin2hex(random_bytes(4)),
            'method' => $method,
            'path' => (string) parse_url($url, PHP_URL_PATH),
        ];

        $this->logger->info('Request to {partner}: {method} {path}', $context + [
            'body' => is_string($body) ? PersonalDataMask::apply($body) : null,
        ]);

        $startedAt = hrtime(true);

        try {
            $response = $client->request($method, $url, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $exception) {
            $this->logger->info('No response from {partner}: {error}', $context + [
                'error' => $exception->getMessage(),
                'duration_ms' => self::milliseconds($startedAt),
            ]);

            throw $exception;
        }

        $this->logger->info('Response from {partner}: {status}', $context + [
            'status' => $status,
            'duration_ms' => self::milliseconds($startedAt),
            'size' => strlen($content),
            'body' => $logContent || $status >= 300 ? PersonalDataMask::apply($content) : null,
        ]);

        return $response->getContent();
    }

    private static function milliseconds(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
