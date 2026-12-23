<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

/**
 * HAL SWORD API: deposits, updates and status of documents. Knows nothing about what is deposited.
 *
 * Only status() is sent again after a failure. HAL may have created the document of a deposit whose answer
 * was lost: such a request throws SwordUnknownResultException, and the caller decides.
 */
final class SwordClient
{
    private const string PACKAGING = 'http://purl.org/net/sword-types/AOfr';
    private const string USER_AGENT = 'Episciences';
    private const int CONNECT_TIMEOUT = 10;
    private const int WRITE_TIMEOUT = 120;
    private const int READ_TIMEOUT = 30;

    /** cURL errors raised before the request is sent: host not resolved, connection refused, TLS handshake failed */
    private const array NOT_SENT_CURL_ERRORS = [6, 7, 35];

    /** Seconds before each new attempt of status() */
    private const array RETRY_DELAYS = [2, 5];

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /**
     * @param (Closure(int): void)|null $sleep waits the given number of seconds
     */
    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly SwordConfig $config,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * Create a document
     *
     * @throws SwordException
     */
    public function deposit(DepositPackage $package, DepositOptions $options): DepositReceipt
    {
        return $this->sendPackage('POST', $this->config->depositUrl(), $package, $options);
    }

    /**
     * Send the metadata and the files of an existing document again. HAL expects the identifier without version.
     *
     * @throws SwordException
     */
    public function replace(HalId $document, DepositPackage $package, DepositOptions $options): DepositReceipt
    {
        $url = $this->config->documentUrl(new HalId($document->identifier));

        return $this->sendPackage('PUT', $url, $package, $options, $document);
    }

    /**
     * Replace the metadata of a document version, its files being kept.
     * Sending the same metadata twice is harmless, so a lost answer is not an unknown result.
     *
     * @throws SwordException
     */
    public function updateMetadata(HalId $document, string $teiXml, DepositOptions $options): void
    {
        self::requireVersion($document);

        $response = $this->send('PUT', $this->config->documentUrl($document), [
            RequestOptions::HEADERS => $options->ownerHeaders() + self::packagingHeaders() + ['Content-Type' => 'text/xml'],
            RequestOptions::BODY => MetadataOnlyTei::fromTei($teiXml),
            RequestOptions::TIMEOUT => self::WRITE_TIMEOUT,
        ], true);

        $this->checkSuccess($response, true);
    }

    /**
     * Delete a document version that is not online yet, or that has no file
     *
     * @throws SwordException
     */
    public function delete(HalId $document, DepositOptions $options): void
    {
        self::requireVersion($document);

        $response = $this->send('DELETE', $this->config->documentUrl($document), [
            RequestOptions::HEADERS => $options->ownerHeaders(),
            RequestOptions::TIMEOUT => self::READ_TIMEOUT,
        ], true);

        $this->checkSuccess($response, true);
    }

    /**
     * @throws SwordException
     */
    public function status(HalId $document): StatusReport
    {
        self::requireVersion($document);

        foreach (self::RETRY_DELAYS as $delay) {
            try {
                return $this->fetchStatus($document);
            } catch (SwordUnavailableException) {
                ($this->sleep)($delay);
            }
        }

        return $this->fetchStatus($document);
    }

    private function fetchStatus(HalId $document): StatusReport
    {
        $response = $this->send('GET', $this->config->documentUrl($document), [
            RequestOptions::TIMEOUT => self::READ_TIMEOUT,
        ], true);

        $reader = $this->checkSuccess($response, true);

        return $reader->status()
            ?? throw new SwordException('HAL returned an unknown document status', $response->getStatusCode(), $document);
    }

    /**
     * @param HalId|null $known document the package is sent to, used when the answer does not repeat it
     */
    private function sendPackage(
        string $method,
        string $url,
        DepositPackage $package,
        DepositOptions $options,
        ?HalId $known = null,
    ): DepositReceipt {
        $response = $this->send($method, $url, [
            RequestOptions::HEADERS => $options->depositHeaders() + self::packagingHeaders() + [
                'Content-Type' => 'application/zip',
                // Names the metadata file inside the archive, not the archive
                'Content-Disposition' => sprintf('attachment; filename="%s"', DepositPackage::METADATA_FILE_NAME),
                'Content-MD5' => $package->md5,
            ],
            RequestOptions::BODY => Utils::streamFor(Utils::tryFopen($package->path, 'rb')),
            RequestOptions::TIMEOUT => self::WRITE_TIMEOUT,
        ], $options->test);

        $receipt = $this->checkSuccess($response, $options->test)->receipt($response->getHeaderLine('Location'));

        if ($receipt->document === null && $known !== null) {
            return new DepositReceipt($known, $receipt->password, $receipt->url);
        }

        if ($receipt->document === null && !$options->test) {
            throw new SwordUnknownResultException('HAL accepted the deposit without giving its identifier', $response->getStatusCode());
        }

        return $receipt;
    }

    /**
     * @param array<string, mixed> $options
     * @param bool $repeatable the request may be sent twice without harm
     */
    private function send(string $method, string $url, array $options, bool $repeatable): ResponseInterface
    {
        $headers = $options[RequestOptions::HEADERS] ?? [];
        $options[RequestOptions::HEADERS] = (is_array($headers) ? $headers : []) + ['User-Agent' => self::USER_AGENT];

        try {
            return $this->httpClient->request($method, $url, $options + [
                RequestOptions::AUTH => [$this->config->login, $this->config->password],
                RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::ALLOW_REDIRECTS => false,
            ]);
        } catch (GuzzleException $e) {
            if ($repeatable || self::wasNotSent($e)) {
                throw new SwordUnavailableException('HAL cannot be reached: ' . $e->getMessage(), null, null, $e);
            }

            throw new SwordUnknownResultException('The answer of HAL was not received: ' . $e->getMessage(), null, null, $e);
        }
    }

    private function checkSuccess(ResponseInterface $response, bool $repeatable): SwordResponseReader
    {
        $statusCode = $response->getStatusCode();
        $reader = SwordResponseReader::read((string)$response->getBody());

        if ($statusCode >= 200 && $statusCode < 300) {
            return $reader;
        }

        if ($reader->isDuplicate()) {
            throw new SwordDuplicateException('HAL already holds this document', $statusCode, $reader->duplicateDocument());
        }

        $message = sprintf('HAL answered HTTP %d: %s', $statusCode, $reader->errorDetail());

        throw match (true) {
            $statusCode === 401, $statusCode === 403 => new SwordAuthenticationException($message, $statusCode),
            $statusCode === 429 => new SwordUnavailableException($message, $statusCode),
            $statusCode >= 500 => $repeatable
                ? new SwordUnavailableException($message, $statusCode)
                : new SwordUnknownResultException($message, $statusCode),
            in_array($statusCode, [400, 406, 409, 412, 413, 415, 422], true) => new SwordMetadataException($message, $statusCode),
            default => new SwordException($message, $statusCode),
        };
    }

    private static function wasNotSent(GuzzleException $e): bool
    {
        return $e instanceof ConnectException
            && in_array($e->getHandlerContext()['errno'] ?? null, self::NOT_SENT_CURL_ERRORS, true);
    }

    private static function requireVersion(HalId $document): void
    {
        if ($document->version === null) {
            throw new InvalidArgumentException('The version of the HAL document is required');
        }
    }

    /**
     * @return array<string, string>
     */
    private static function packagingHeaders(): array
    {
        return ['Packaging' => self::PACKAGING, 'X-Packaging' => self::PACKAGING];
    }
}
