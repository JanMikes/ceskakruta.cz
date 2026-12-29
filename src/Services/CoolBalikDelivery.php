<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use CeskaKruta\Web\Exceptions\CoolBalikUnavailable;
use CeskaKruta\Web\Services\Http\LoggedApiRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CoolBalikDelivery
{
    public const DELIVERY_PLACE_ID = 21;

    // Boxxi is asked again after this many seconds, so that not every page waits for it during an outage
    private const RETRY_AFTER = 60;

    public function __construct(
        #[Target('coolbalik.client')]
        readonly private HttpClientInterface $coolbalikClient,
        readonly private CacheInterface $cache,
        #[Autowire(env: 'COOLBALIK_TOKEN')]
        readonly private string $token,
        #[Autowire(env: 'BOXXI_API_URL')]
        readonly private string $apiUrl,
        readonly private LoggedApiRequest $apiRequest,
        readonly private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<int, int>
     *
     * @throws CoolBalikUnavailable
     */
    public function getAllowedDaysForPostalCode(string $postalCode): array
    {
        return $this->getMapping()[self::normalize($postalCode)] ?? [];
    }

    /**
     * @throws CoolBalikUnavailable
     */
    public function canDeliverToPostalCode(string $postalCode): bool
    {
        return isset($this->getMapping()[self::normalize($postalCode)]);
    }

    /**
     * "602 00" is the usual way to write 60200
     */
    private static function normalize(string $postalCode): int
    {
        return (int) str_replace(' ', '', $postalCode);
    }

    /**
     * @var null|array<int, array<int, int>>
     */
    private static null|array $mapping = null;

    /**
     * @return array<int, array<int, int>>
     *
     * @throws CoolBalikUnavailable
     */
    public function getMapping(): array
    {
        // Without the settings no request is sent: CoolBalík delivers nowhere
        if ($this->token === '' || $this->apiUrl === '') {
            return [];
        }

        if (self::$mapping === null) {
            $cacheKey = 'coolbalik_postal_codes';

            // null = failure, it must not be taken for "delivers nowhere"
            self::$mapping = $this->cache->get($cacheKey, function (ItemInterface $item): null|array {
                try {
                    $mapping = $this->loadMapping();
                } catch (ExceptionInterface | \JsonException | \UnexpectedValueException $exception) {
                    $this->logger->error('Boxxi delivery areas are not available: ' . $exception->getMessage(), ['exception' => $exception]);
                    $item->expiresAfter(self::RETRY_AFTER);

                    return null;
                }

                $item->expiresAt(new \DateTimeImmutable('+1 day'));

                return $mapping;
            });
        }

        return self::$mapping ?? throw new CoolBalikUnavailable();
    }

    /**
     * @return non-empty-array<int, array<int, int>>
     */
    private function loadMapping(): array
    {
        $content = $this->apiRequest->send($this->coolbalikClient, 'boxxi', 'GET', '/areas', ['timeout' => 5, 'max_duration' => 10], logContent: false);
        $json = json_decode($content, true, flags: JSON_THROW_ON_ERROR);

        foreach (is_array($json) ? $json : [null] as $area) {
            if (!is_array($area) || !is_array($area['Days'] ?? null) || !is_array($area['CodesArray'] ?? null)) {
                throw new \UnexpectedValueException('Unknown format of the areas');
            }
        }

        /**
         * @var array<array{
         *     Days: array<string>,
         *     CodesArray: array<int>
         *  }> $json
         */
        $mapping = $this->parseResponseToPostalCodesAllowedDays($json);

        if ($mapping === []) {
            throw new \UnexpectedValueException('No areas in the answer');
        }

        return $mapping;
    }

    /**
     * @param array<array{
     *     Days: array<string>,
     *     CodesArray: array<int>
     *  }> $data
     * @return array<int, array<int, int>>
     */
    private function parseResponseToPostalCodesAllowedDays(array $data): array
    {
        $daysMapping = [
            'Monday' => 1,
            'Tuesday' => 2,
            'Wednesday' => 3,
            'Thursday' => 4,
            'Friday' => 5,
            'Saturday' => 6,
            'Sunday' => 7,
        ];

        /** @var array<int, array<int, int>> $postalCodes */
        $postalCodes = [];

        foreach ($data as $area) {

            foreach ($area['CodesArray'] as $postalCode) {
                $postalCodes[$postalCode] = [];

                foreach ($area['Days'] as $day) {
                    $postalCodes[$postalCode][] = $daysMapping[$day] ?? -1;
                }
            }

        }

        return $postalCodes;
    }
}
