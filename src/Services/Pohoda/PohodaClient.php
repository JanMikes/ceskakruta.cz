<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Pohoda;

use CeskaKruta\Web\Exceptions\PohodaRefusedDocument;
use CeskaKruta\Web\Exceptions\PohodaRequestFailed;
use CeskaKruta\Web\Exceptions\PohodaUnreachable;
use CeskaKruta\Web\Services\Http\LoggedApiRequest;
use CeskaKruta\Web\Value\Admin\AdminOrder;
use CeskaKruta\Web\Value\Admin\PohodaResponse;
use CeskaKruta\Web\Value\Admin\PohodaSyncResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Pohoda mServer XML API (old `libs/services/Pohoda.php`). Transport errors, non-2xx responses and
 * documents that Pohoda refused are failures.
 */
readonly final class PohodaClient
{
    // Seconds to connect: a turned off Pohoda must not block the administration
    private const int CONNECT_TIMEOUT = 10;
    private const int RESPONSE_TIMEOUT = 60;
    private const int REQUEST_TIMEOUT = 90;

    public function __construct(
        private HttpClientInterface $httpClient,
        private PohodaOrderXmlFactory $xmlFactory,
        private LoggedApiRequest $apiRequest,
        private LoggerInterface $logger,
        #[Autowire(env: 'POHODA_URL')]
        private string $url,
        #[Autowire(env: 'POHODA_AUTHORIZATION')]
        private string $authorization,
    ) {
    }

    /**
     * @throws PohodaRequestFailed
     */
    public function findAddressId(AdminOrder $order): null|string
    {
        // A refused search is taken for "not found", the address is then created
        return $this->send($this->xmlFactory->searchAddressXml($order))->firstValue('//lAdb:addressbook/adb:addressbookHeader/adb:id');
    }

    /**
     * @throws PohodaRequestFailed
     */
    public function createAddress(AdminOrder $order): string
    {
        $response = $this->send($this->xmlFactory->createAddressXml($order));

        if ($response->isRefused()) {
            throw $this->refused($response);
        }

        return $response->firstValue('//adb:addressbookResponse/rdc:producedDetails/rdc:id')
            ?? throw new PohodaRequestFailed('Pohoda did not return the id of the created address.');
    }

    /**
     * The number of the order is unique in Pohoda (`checkDuplicity`): a document sent again, e.g. after a lost answer, is not
     * created twice.
     *
     * @throws PohodaRequestFailed
     */
    public function sendOrder(string $xml): PohodaSyncResult
    {
        $response = $this->send($xml);

        if ($response->isDuplicate()) {
            return PohodaSyncResult::AlreadyThere;
        }

        return $response->isRefused() ? throw $this->refused($response) : PohodaSyncResult::Created;
    }

    /**
     * @throws PohodaRequestFailed
     */
    private function send(string $xml): PohodaResponse
    {
        if ($this->url === '' || $this->authorization === '') {
            $this->logger->warning('Pohoda is not configured, the request was not sent.');

            throw new PohodaRequestFailed('Pohoda is not configured.');
        }

        // Many orders can be sent by one click: the limit of the page starts again with every request. The console has no limit.
        if ((int) ini_get('max_execution_time') > 0) {
            set_time_limit(self::REQUEST_TIMEOUT + 30);
        }

        try {
            $content = $this->apiRequest->send($this->httpClient, 'pohoda', 'POST', $this->url, [
                'max_connect_duration' => self::CONNECT_TIMEOUT,
                'timeout' => self::RESPONSE_TIMEOUT,
                'max_duration' => self::REQUEST_TIMEOUT,
                'headers' => [
                    'Content-Type' => 'text/xml',
                    'STW-Authorization' => $this->authorization,
                    'User-Agent' => 'CeskaKruta.cz web API',
                ],
                'body' => $xml,
            ]);
        } catch (ExceptionInterface $exception) {
            $this->logger->error('Pohoda request failed: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);

            throw $exception instanceof TransportExceptionInterface
                ? new PohodaUnreachable('Pohoda did not answer.', previous: $exception)
                : new PohodaRequestFailed('Pohoda request failed.', previous: $exception);
        }

        return PohodaResponse::fromXml($content);
    }

    private function refused(PohodaResponse $response): PohodaRefusedDocument
    {
        $this->logger->error('Pohoda refused a document: {reason}', ['reason' => $response->reason()]);

        return new PohodaRefusedDocument($response->reason());
    }
}
