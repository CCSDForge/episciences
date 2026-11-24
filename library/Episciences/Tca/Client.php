<?php

declare(strict_types=1);

namespace Episciences\Tca;

use Closure;
use Episciences\Tca\Config\TcaConfig;
use Episciences\Tca\Contract\ManuscriptFile;
use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Dto\PdfStatus;
use Episciences\Tca\Dto\SimilarityReport;
use Episciences\Tca\Dto\Submission;
use Episciences\Tca\Dto\Webhook;
use Episciences\Tca\Dto\WebhookEventType;
use Episciences\Tca\Exception\ConflictException;
use Episciences\Tca\Exception\EulaRequiredException;
use Episciences\Tca\Exception\FileAlreadyUploadedException;
use Episciences\Tca\Exception\InvalidResponseException;
use Episciences\Tca\Exception\NotFoundException;
use Episciences\Tca\Exception\OutcomeUnknownException;
use Episciences\Tca\Exception\RequestRejectedException;
use Episciences\Tca\Exception\SubmissionNotReadyException;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Exception\TransientApiException;
use Episciences\Tca\Http\RequestLogMiddleware;
use Episciences\Tca\Http\RetryMiddleware;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Http\TcaOptions;
use Episciences\Tca\Request\SimilarityRequest;
use Episciences\Tca\Request\SubmissionRequest;
use Episciences\Tca\Request\ViewerLaunchRequest;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Internal client of the Turnitin Core API (spec §4.0): one method per endpoint in scope.
 *
 * - Every request carries the API key and the X-Turnitin-Integration-* headers (spec §4.2).
 * - Transport errors, 429 and 5xx are retried by RetryMiddleware; what is left reaches the caller as a
 *   TcaApiException. Callers branch on the exception class and on isRetryable(), never on the error body (§3.7).
 * - Exception messages hold the endpoint and the HTTP status only: they end up on the console and in the Messenger
 *   failure store, outside the redacted logs. The start of an error body is logged instead, where it is redacted.
 * - Every attempt is logged by RequestLogMiddleware; the options of the calls that matter for the certification
 *   (submission creation, report generation, viewer launch) are logged here. RedactionProcessor masks the secrets.
 */
final readonly class Client
{
    public const int CONNECT_TIMEOUT = 10;
    public const int TIMEOUT = 60;
    /** Upload of a file of up to 100 MB. */
    public const int UPLOAD_TIMEOUT = 900;
    public const int DOWNLOAD_TIMEOUT = 600;

    /** Longest part of an error body copied to the logs, for debugging only. */
    private const int ERROR_BODY_MAX_LENGTH = 300;
    /** Turnitin ids are UUIDs; anything else must not reach a URL path ("..", "/", "?"). */
    private const string ID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';
    private const string PDF_MAGIC = '%PDF-';

    public function __construct(
        private ClientInterface $http,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @param callable|null $handler Guzzle handler, replaced by a MockHandler in tests
     * @param (Closure(float): void)|null $sleep wait between retries, replaced in tests
     */
    public static function create(
        TcaConfig $config,
        LoggerInterface $logger,
        ?callable $handler = null,
        ?RetryPolicy $retryPolicy = null,
        ?Closure $sleep = null
    ): self {
        $stack = HandlerStack::create($handler);
        // HandlerStack wraps in push order: the first pushed is the outermost. The retry middleware goes first so
        // that the log middleware, inside it, records every attempt and not only the last one
        $stack->push(new RetryMiddleware($retryPolicy ?? new RetryPolicy(), $logger, $sleep), 'tca_retry');
        $stack->push(new RequestLogMiddleware($logger), 'tca_log');

        $headers = [
            'Authorization' => 'Bearer ' . $config->apiKey,
            'X-Turnitin-Integration-Name' => TcaConfig::INTEGRATION_NAME,
            'X-Turnitin-Integration-Version' => $config->integrationVersion,
            'Accept' => 'application/json',
        ];

        // Same User-Agent as the other outgoing calls of the platform
        $userAgent = defined('EPISCIENCES_USER_AGENT') ? (string)constant('EPISCIENCES_USER_AGENT') : '';

        if ($userAgent !== '') {
            $headers['User-Agent'] = $userAgent;
        }

        $http = new GuzzleClient([
            'handler' => $stack,
            'base_uri' => $config->apiRoot(),
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT,
            RequestOptions::TIMEOUT => self::TIMEOUT,
            RequestOptions::HEADERS => $headers,
        ]);

        return new self($http, $logger);
    }

    /**
     * GET /features-enabled: what the license covers.
     *
     * @throws TcaApiException
     */
    public function getFeaturesEnabled(): FeaturesEnabled
    {
        return $this->json('GET', 'features-enabled', [], [], FeaturesEnabled::fromPayload(...));
    }

    /**
     * POST /submissions: creates a submission (billable), without its file.
     *
     * Not idempotent: an ambiguous failure raises OutcomeUnknownException, never retried automatically.
     *
     * @throws TcaApiException
     */
    public function createSubmission(SubmissionRequest $request): Submission
    {
        $this->logger->info('Creating a Turnitin submission', [
            'owner' => (string)$request->ownerUid,
            'submitter' => (string)$request->submitterUid,
            'docid' => $request->docId,
            'body' => $request->toLogArray(),
        ]);

        return $this->json('POST', 'submissions', [], [
            RequestOptions::JSON => $request->toArray(),
            TcaOptions::IDEMPOTENT => false,
        ], Submission::fromPayload(...));
    }

    /**
     * PUT /submissions/{id}/original: streams the manuscript (spec §4.4.2).
     *
     * The file name is URL-encoded inside the quoted filename parameter (not the RFC 5987 filename*= form), as
     * Turnitin requires for UTF-8 names. Content-Length is always sent: no chunked transfer encoding, since the
     * documented 413 and 422 answers are evaluated before the body is read.
     *
     * The stream is rewound before each HTTP attempt and closed afterwards, on success as on failure, to release the
     * temporary or local file (spec §2.1).
     *
     * @throws InvalidArgumentException the submission id is not a Turnitin id
     * @throws InvalidArgumentException the file breaks the size or name guarantees of ManuscriptFile
     * @throws FileAlreadyUploadedException the submission already holds a file: final, the earlier upload went through
     * @throws TcaApiException
     */
    public function uploadOriginal(string $submissionId, ManuscriptFile $file): void
    {
        try {
            // Already guaranteed by ManuscriptFile; kept as a defensive check before a billable upload (spec §4.4.2)
            if ($file->size <= 0 || $file->size > ManuscriptFile::MAX_SIZE) {
                throw new InvalidArgumentException(sprintf('Invalid manuscript size: %d bytes (1 to %d accepted).', $file->size, ManuscriptFile::MAX_SIZE));
            }

            if (pathinfo($file->fileName, PATHINFO_EXTENSION) === '') {
                throw new InvalidArgumentException(sprintf('The manuscript file name "%s" has no extension.', $file->fileName));
            }

            if ($file->stream->isSeekable()) {
                $file->stream->rewind();
            }

            $this->logger->info('Uploading the manuscript to Turnitin', [
                'submission_id' => $submissionId,
                'file_name' => $file->fileName,
                'size' => $file->size,
                'mime_type' => $file->mimeType,
            ]);

            $this->send('PUT', 'submissions/{id}/original', ['id' => $submissionId], [
                RequestOptions::BODY => $file->stream,
                RequestOptions::TIMEOUT => self::UPLOAD_TIMEOUT,
                RequestOptions::HEADERS => [
                    'Content-Type' => 'binary/octet-stream',
                    'Content-Disposition' => self::contentDisposition($file->fileName),
                    'Content-Length' => (string)$file->size,
                ],
            ]);
        } catch (ConflictException $e) {
            throw new FileAlreadyUploadedException($e->getMessage(), $e->endpoint, $e->httpStatus, $e->submissionId, $e);
        } finally {
            $file->stream->close();
        }
    }

    /**
     * GET /submissions/{id}: status and asynchronous error code; polling backstop of SUBMISSION_COMPLETE.
     *
     * @throws InvalidArgumentException the id is not a Turnitin id
     * @throws TcaApiException
     */
    public function getSubmission(string $submissionId): Submission
    {
        return $this->json('GET', 'submissions/{id}', ['id' => $submissionId], [], Submission::fromPayload(...));
    }

    /**
     * DELETE /submissions/{id}?hard=true: irreversible purge of the file, extracted text and reports
     * (GDPR article 17, spec §4.4.4). A NotFoundException means there is nothing left to delete;
     * a ConflictException that the submission is in ERROR state.
     *
     * @throws InvalidArgumentException the id is not a Turnitin id
     * @throws TcaApiException
     */
    public function deleteSubmission(string $submissionId): void
    {
        $this->send('DELETE', 'submissions/{id}', ['id' => $submissionId], [RequestOptions::QUERY => ['hard' => 'true']]);
    }

    /**
     * PUT /submissions/{id}/similarity: requests the similarity report. Calling it again on a submission that already
     * has a report replaces the report (not billed again) and sends a new SIMILARITY_COMPLETE.
     *
     * The settings should first go through FeatureDiscovery::adapt(), which drops what the license does not cover.
     *
     * @throws SubmissionNotReadyException the file is not processed yet: retry later
     * @throws InvalidArgumentException the id is not a Turnitin id
     * @throws TcaApiException
     */
    public function requestSimilarityReport(string $submissionId, SimilarityRequest $request): void
    {
        $body = $request->toArray();
        $this->logger->info('Requesting a Turnitin similarity report', ['submission_id' => $submissionId, 'settings' => $body]);

        try {
            $this->send('PUT', 'submissions/{id}/similarity', ['id' => $submissionId], [RequestOptions::JSON => $body]);
        } catch (ConflictException $e) {
            throw new SubmissionNotReadyException($e->getMessage(), $e->endpoint, $e->httpStatus, $e->submissionId, $e);
        }
    }

    /**
     * GET /submissions/{id}/similarity: scores and top matches; polling backstop of SIMILARITY_COMPLETE.
     *
     * @throws InvalidArgumentException the id is not a Turnitin id
     * @throws TcaApiException
     */
    public function getSimilarityReport(string $submissionId): SimilarityReport
    {
        return $this->json('GET', 'submissions/{id}/similarity', ['id' => $submissionId], [], SimilarityReport::fromPayload(...));
    }

    /**
     * POST /submissions/{id}/viewer-url: signed URL of the Turnitin viewer, valid less than a minute.
     *
     * The URL embeds a bearer token: it is returned once to the caller and never logged, stored or put in an error
     * message (spec §4.5.2).
     *
     * @throws InvalidArgumentException the id is not a Turnitin id
     * @throws TcaApiException
     */
    public function createViewerUrl(string $submissionId, ViewerLaunchRequest $request): string
    {
        $body = $request->toArray();
        $this->logger->info('Requesting a Turnitin viewer URL', ['submission_id' => $submissionId, 'options' => $body]);

        return $this->json(
            'POST',
            'submissions/{id}/viewer-url',
            ['id' => $submissionId],
            [RequestOptions::JSON => $body],
            static fn(Payload $payload): string => $payload->requiredString('viewer_url')
        );
    }

    /**
     * POST /submissions/{id}/similarity/pdf: starts the rendering of the report PDF; returns the PDF id.
     * The end of the rendering is announced by the PDF_STATUS webhook.
     *
     * @throws InvalidArgumentException the id is not a Turnitin id
     * @throws TcaApiException
     */
    public function requestPdf(string $submissionId, string $locale = 'en'): string
    {
        return $this->json(
            'POST',
            'submissions/{id}/similarity/pdf',
            ['id' => $submissionId],
            [RequestOptions::JSON => ['locale' => $locale]],
            static fn(Payload $payload): string => $payload->requiredString('id')
        );
    }

    /**
     * GET /submissions/{id}/similarity/pdf/{pdf_id}/status: only for the polling backstop, since polling it often
     * easily gets the integration throttled.
     *
     * Turnitin signals the state through the HTTP status too: 202 while pending, 409 when the rendering failed.
     *
     * @throws InvalidArgumentException the id is not a Turnitin id
     * @throws TcaApiException
     */
    public function getPdfStatus(string $submissionId, string $pdfId): PdfStatus
    {
        $template = 'submissions/{id}/similarity/pdf/{pdf_id}/status';
        $params = ['id' => $submissionId, 'pdf_id' => $pdfId];
        $response = $this->send('GET', $template, $params, [], [409]);

        return match ($response->getStatusCode()) {
            409 => PdfStatus::FAILED,
            202 => PdfStatus::PENDING,
            default => $this->hydrate(
                $response,
                'GET /' . $template,
                $submissionId,
                static fn(Payload $payload): PdfStatus => PdfStatus::fromApi($payload->optionalString('status'))
            ),
        };
    }

    /**
     * GET /submissions/{id}/similarity/pdf/{pdf_id}: streams the PDF into a new file, never through memory.
     * Turnitin keeps the PDF 14 days only, hence the local archive.
     *
     * The file is created exclusively before the call (an existing file or link is never overwritten nor followed),
     * and removed again unless a PDF was received.
     *
     * @param string $targetPath file to create in an existing writable directory; it must not exist
     * @return int size of the downloaded file, in bytes
     * @throws InvalidArgumentException an id is not a Turnitin id
     * @throws InvalidArgumentException the file cannot be created (exists, missing or read-only directory): local, final
     * @throws TcaApiException TransientApiException while the PDF is still pending (202),
     *                         ConflictException when its rendering failed (409),
     *                         InvalidResponseException when the answer is not a PDF
     */
    public function downloadPdf(string $submissionId, string $pdfId, string $targetPath): int
    {
        $template = 'submissions/{id}/similarity/pdf/{pdf_id}';
        $endpoint = 'GET /' . $template;
        $this->claimFile($targetPath);

        try {
            // Guzzle reopens the path with w+ at each attempt: a retried download starts from an empty file
            $response = $this->send('GET', $template, ['id' => $submissionId, 'pdf_id' => $pdfId], [
                RequestOptions::SINK => $targetPath,
                RequestOptions::TIMEOUT => self::DOWNLOAD_TIMEOUT,
                RequestOptions::HEADERS => ['Accept' => 'application/pdf'],
            ]);
            $response->getBody()->close();

            if ($response->getStatusCode() === 202) {
                throw new TransientApiException($endpoint . ': the PDF is not ready yet', $endpoint, 202, $submissionId);
            }

            if (file_get_contents($targetPath, false, null, 0, strlen(self::PDF_MAGIC)) !== self::PDF_MAGIC) {
                throw new InvalidResponseException($endpoint . ': the answer is not a PDF', $endpoint, $response->getStatusCode(), $submissionId);
            }
        } catch (Throwable $e) {
            if (is_file($targetPath)) {
                unlink($targetPath);
            }

            throw $e;
        }

        clearstatcache(true, $targetPath);
        $size = filesize($targetPath);

        return $size === false ? 0 : $size;
    }

    /**
     * POST /webhooks: registers the platform callback URL (spec §4.6).
     *
     * @param string $signingSecret base64-encoded secret used by Turnitin to sign the payloads
     * @param list<WebhookEventType> $eventTypes
     * @throws TcaApiException
     */
    public function createWebhook(string $url, string $signingSecret, array $eventTypes, string $description): Webhook
    {
        $events = array_map(static fn(WebhookEventType $type): string => $type->value, $eventTypes);
        $this->logger->info('Registering the Turnitin webhook', ['url' => $url, 'event_types' => $events]);

        return $this->json('POST', 'webhooks', [], [
            RequestOptions::JSON => [
                'url' => $url,
                'signing_secret' => $signingSecret,
                'event_types' => $events,
                'description' => $description,
            ],
            TcaOptions::IDEMPOTENT => false,
        ], Webhook::fromPayload(...));
    }

    /**
     * GET /webhooks: the webhooks registered for the integration scope, to register ours idempotently.
     *
     * @return list<Webhook>
     * @throws TcaApiException
     */
    public function listWebhooks(): array
    {
        return $this->json(
            'GET',
            'webhooks',
            [],
            [],
            static fn(Payload $payload): array => array_map(Webhook::fromPayload(...), $payload->items())
        );
    }

    /**
     * Content-Disposition of the upload: only the value of the filename parameter is URL-encoded,
     * e.g. inline; filename="%C3%89tude%20pr%C3%A9liminaire.pdf".
     */
    public static function contentDisposition(string $fileName): string
    {
        return sprintf('inline; filename="%s"', rawurlencode($fileName));
    }

    /**
     * Sends a request and hydrates its JSON answer.
     *
     * @template T
     * @param array<string, string> $params values of the {placeholders} of the template
     * @param array<string, mixed> $options
     * @param Closure(Payload): T $factory
     * @return T
     * @throws InvalidArgumentException an id is not a Turnitin id
     * @throws TcaApiException
     */
    private function json(string $method, string $template, array $params, array $options, Closure $factory): mixed
    {
        $response = $this->send($method, $template, $params, $options);

        return $this->hydrate($response, $method . ' /' . $template, $params['id'] ?? null, $factory);
    }

    /**
     * Sends a request and maps the failures to exceptions.
     *
     * @param string $template path relative to /api/v1/, e.g. "submissions/{id}/similarity"; also the endpoint label
     * @param array<string, string> $params values of the {placeholders}; "id" is the submission id
     * @param array<string, mixed> $options
     * @param list<int> $passThrough error statuses returned to the caller instead of being thrown
     * @throws InvalidArgumentException an id is not a Turnitin id
     * @throws TcaApiException
     */
    private function send(string $method, string $template, array $params = [], array $options = [], array $passThrough = []): ResponseInterface
    {
        $endpoint = $method . ' /' . $template;
        $submissionId = $params['id'] ?? null;
        $options[TcaOptions::ENDPOINT] = $endpoint;
        $options[TcaOptions::SUBMISSION_ID] = $submissionId;
        $idempotent = TcaOptions::isIdempotent($options);

        try {
            $response = $this->http->request($method, $this->path($template, $params), $options);
        } catch (GuzzleException $e) {
            throw $this->transportFailure($e, $endpoint, $submissionId, $idempotent);
        }

        $status = $response->getStatusCode();

        if (($status >= 200 && $status < 300) || in_array($status, $passThrough, true)) {
            return $response;
        }

        throw $this->statusFailure($response, $endpoint, $submissionId, $idempotent);
    }

    private function transportFailure(GuzzleException $e, string $endpoint, ?string $submissionId, bool $idempotent): TcaApiException
    {
        if (!$idempotent && !RetryPolicy::wasNotSent($e)) {
            $this->logger->warning('Non-idempotent Turnitin call failed after it was sent: it may have been processed', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return new OutcomeUnknownException($endpoint . ': no answer, the request may have been processed', $endpoint, null, $submissionId, $e);
        }

        return new TransientApiException($endpoint . ': Turnitin unreachable', $endpoint, null, $submissionId, $e);
    }

    private function statusFailure(ResponseInterface $response, string $endpoint, ?string $submissionId, bool $idempotent): TcaApiException
    {
        $status = $response->getStatusCode();
        $message = sprintf('%s: HTTP %d', $endpoint, $status);

        // The body is a debug message: logged (and redacted there), never parsed nor put in the exception
        $this->logger->warning('Turnitin error response', [
            'endpoint' => $endpoint,
            'submission_id' => $submissionId,
            'http_status' => $status,
            'error_body' => $this->errorExcerpt($response),
        ]);

        if ($status === 451) {
            $this->logger->error('Turnitin requires the EULA (HTTP 451): not expected under the Crossref agreement, check tenant.require_eula', [
                'endpoint' => $endpoint,
                'submission_id' => $submissionId,
            ]);
        }

        if (RetryPolicy::isTransientStatus($status)) {
            return !$idempotent && !RetryPolicy::isNotProcessedStatus($status)
                ? new OutcomeUnknownException($message . ', the request may have been processed', $endpoint, $status, $submissionId)
                : new TransientApiException($message, $endpoint, $status, $submissionId);
        }

        return match ($status) {
            404 => new NotFoundException($message, $endpoint, $status, $submissionId),
            409 => new ConflictException($message, $endpoint, $status, $submissionId),
            451 => new EulaRequiredException($message, $endpoint, $status, $submissionId),
            default => new RequestRejectedException($message, $endpoint, $status, $submissionId),
        };
    }

    private function errorExcerpt(ResponseInterface $response): string
    {
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $excerpt = mb_strcut($body->read(self::ERROR_BODY_MAX_LENGTH * 2), 0, self::ERROR_BODY_MAX_LENGTH, 'UTF-8');

        return trim(preg_replace('/\s+/', ' ', $excerpt) ?? '');
    }

    /**
     * @template T
     * @param Closure(Payload): T $factory
     * @return T
     * @throws InvalidResponseException the body is not JSON or misses a mandatory field
     */
    private function hydrate(ResponseInterface $response, string $endpoint, ?string $submissionId, Closure $factory): mixed
    {
        try {
            return $factory(Payload::fromJson((string)$response->getBody()));
        } catch (InvalidArgumentException $e) {
            throw new InvalidResponseException(sprintf('%s: unexpected response: %s', $endpoint, $e->getMessage()), $endpoint, $response->getStatusCode(), $submissionId, $e);
        }
    }

    /**
     * Fills the placeholders of a path template with validated, URL-encoded ids.
     *
     * @param array<string, string> $params
     * @throws InvalidArgumentException an id is missing or is not a Turnitin id
     */
    private function path(string $template, array $params): string
    {
        preg_match_all('/\{(\w+)}/', $template, $placeholders);
        $replacements = [];

        foreach ($placeholders[1] as $name) {
            $value = $params[$name] ?? '';

            if (preg_match(self::ID_PATTERN, $value) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid Turnitin %s: "%s".', $name, $value));
            }

            $replacements['{' . $name . '}'] = rawurlencode($value);
        }

        return strtr($template, $replacements);
    }

    /**
     * Creates the target file exclusively ("x" mode fails on any existing file or link), so that a download never
     * overwrites anything, and a missing or read-only directory fails here, locally, instead of being retried.
     *
     * @throws InvalidArgumentException
     */
    private function claimFile(string $path): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) || !is_writable($directory)) {
            throw new InvalidArgumentException(sprintf('%s is not a writable directory.', $directory));
        }

        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            throw new InvalidArgumentException(sprintf('%s cannot be created: it may already exist.', $path));
        }

        fclose($handle);
    }
}
