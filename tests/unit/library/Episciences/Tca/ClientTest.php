<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca;

use DateTimeImmutable;
use Episciences\Tca\Client;
use Episciences\Tca\Contract\ManuscriptFile;
use Episciences\Tca\Dto\PdfStatus;
use Episciences\Tca\Dto\SubmissionStatus;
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
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Log\RedactionProcessor;
use Episciences\Tca\Request\JournalOwner;
use Episciences\Tca\Request\SimilarityRequest;
use Episciences\Tca\Request\SubmissionRequest;
use Episciences\Tca\Request\ViewerLaunchRequest;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Offline tests of the Turnitin client: every answer comes from a MockHandler (spec §3.6).
 *
 * @covers \Episciences\Tca\Client
 * @covers \Episciences\Tca\Http\RetryMiddleware
 * @covers \Episciences\Tca\Http\RequestLogMiddleware
 * @covers \Episciences\Tca\Http\TcaOptions
 * @covers \Episciences\Tca\Exception\TcaApiException
 * @covers \Episciences\Tca\Exception\TransientApiException
 * @covers \Episciences\Tca\Exception\RequestRejectedException
 * @covers \Episciences\Tca\Exception\InvalidResponseException
 * @covers \Episciences\Tca\Exception\OutcomeUnknownException
 * @covers \Episciences\Tca\Exception\SubmissionNotReadyException
 */
final class ClientTest extends TestCase
{
    use TcaTestTrait;

    private const string SUBMISSION_ID = 'e884f478-9757-41c7-80da-37b94ebb2838';

    private ?MockHandler $mock = null;
    private ?TestHandler $logs = null;
    /** @var list<RequestInterface> */
    private array $sent = [];
    /** @var list<string> body of each request, read from where the stream stood when it was sent */
    private array $sentBodies = [];
    /** @var list<int> position of the body stream when each request was sent */
    private array $sentPositions = [];
    /** @var list<float> */
    private array $sleeps = [];
    private ?string $pdfPath = null;

    protected function tearDown(): void
    {
        if ($this->pdfPath !== null && is_file($this->pdfPath)) {
            unlink($this->pdfPath);
        }
    }

    public function testSendsTheMandatoryHeadersOnEveryRequest(): void
    {
        $client = $this->client([new Response(200, [], '{"tenant":{"require_eula":false}}')]);

        $client->getFeaturesEnabled();

        $request = $this->sent[0];
        self::assertSame('https://tenant.turnitin.com/api/v1/features-enabled', (string)$request->getUri());
        self::assertSame('Bearer ' . self::$tcaApiKey, $request->getHeaderLine('Authorization'));
        self::assertSame('Episciences', $request->getHeaderLine('X-Turnitin-Integration-Name'));
        self::assertSame('9f8e7d6', $request->getHeaderLine('X-Turnitin-Integration-Version'));
    }

    public function testCreatesASubmissionAndLogsOwnerAndSubmitterOnly(): void
    {
        $client = $this->client([new Response(201, [], '{"id":"' . self::SUBMISSION_ID . '","owner":"42","status":"CREATED","created_time":"2017-11-06T01:42:56.017Z"}')], redacted: false);

        $submission = $client->createSubmission($this->submissionRequest());

        self::assertSame(self::SUBMISSION_ID, $submission->id);
        self::assertSame(SubmissionStatus::CREATED, $submission->status);
        self::assertSame('POST', $this->sent[0]->getMethod());
        self::assertSame('application/json', $this->sent[0]->getHeaderLine('Content-Type'));
        $body = json_decode($this->sentBodies[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ada@example.org', $body['metadata']['group_context']['owners'][0]['email']);

        $record = $this->recordContaining('Creating a Turnitin submission');
        self::assertSame('42', $record->context['owner']);
        self::assertSame('7', $record->context['submitter']);
        // Without the redaction processor: the names and emails of the chief editors are never handed to the logger
        $this->assertNoLogContains('ada@example.org');
        $this->assertNoLogContains('Lovelace');
    }

    public function testUploadsTheManuscriptWithTheExpectedHeaderBytes(): void
    {
        $client = $this->client([new Response(202)]);
        $stream = Utils::streamFor('%PDF-1.4 content');
        $stream->seek(5);

        $client->uploadOriginal(self::SUBMISSION_ID, new ManuscriptFile($stream, 'Étude préliminaire (v2).pdf', 16, 'application/pdf'));

        $request = $this->sent[0];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/api/v1/submissions/' . self::SUBMISSION_ID . '/original', $request->getUri()->getPath());
        self::assertSame('binary/octet-stream', $request->getHeaderLine('Content-Type'));
        self::assertSame('inline; filename="%C3%89tude%20pr%C3%A9liminaire%20%28v2%29.pdf"', $request->getHeaderLine('Content-Disposition'));
        self::assertSame('16', $request->getHeaderLine('Content-Length'));
        self::assertFalse($request->hasHeader('Transfer-Encoding'));
        // The stream had been read up to byte 5: the client rewinds it before sending
        self::assertSame([0], $this->sentPositions);
        self::assertSame('%PDF-1.4 content', $this->sentBodies[0]);
    }

    public function testTheEncodedFileNameDecodesBackToTheOriginal(): void
    {
        $name = 'Réponse aux relecteurs – « final ».docx';

        self::assertSame(1, preg_match('/filename="([^"]+)"/', Client::contentDisposition($name), $m));
        self::assertSame($name, rawurldecode($m[1]));
    }

    public function testClosesTheStreamAfterTheUpload(): void
    {
        $client = $this->client([new Response(202)]);
        $stream = Utils::streamFor('%PDF-1.4');

        $client->uploadOriginal(self::SUBMISSION_ID, new ManuscriptFile($stream, 'paper.pdf', 8, 'application/pdf'));

        self::assertNull($stream->detach());
    }

    /**
     * @dataProvider rejectedUploadProvider
     */
    public function testClosesTheStreamWhenTheUploadIsRejected(int $status): void
    {
        $client = $this->client([new Response($status)]);
        $stream = Utils::streamFor('%PDF-1.4');

        try {
            $client->uploadOriginal(self::SUBMISSION_ID, new ManuscriptFile($stream, 'paper.pdf', 8, 'application/pdf'));
            self::fail('The rejection must be reported.');
        } catch (RequestRejectedException $e) {
            self::assertSame($status, $e->httpStatus);
            self::assertFalse($e->isRetryable());
        }

        self::assertNull($stream->detach());
        self::assertCount(1, $this->sent);
    }

    /** @return array<string, array{int}> */
    public static function rejectedUploadProvider(): array
    {
        return ['too large' => [413], 'empty' => [422]];
    }

    public function testRewindsTheStreamBeforeRetryingTheUpload(): void
    {
        $client = $this->client([new Response(503), new Response(500), new Response(202)]);

        $client->uploadOriginal(self::SUBMISSION_ID, new ManuscriptFile(Utils::streamFor('%PDF-1.4 content'), 'paper.pdf', 16, 'application/pdf'));

        self::assertSame([0, 0, 0], $this->sentPositions);
        self::assertSame(array_fill(0, 3, '%PDF-1.4 content'), $this->sentBodies);
    }

    public function testNeverResendsABodyThatCannotBeRewound(): void
    {
        $client = $this->client([new Response(503), new Response(202)]);
        $stream = new NoSeekStream(Utils::streamFor('%PDF-1.4'));

        try {
            $client->uploadOriginal(self::SUBMISSION_ID, new ManuscriptFile($stream, 'paper.pdf', 8, 'application/pdf'));
            self::fail('The 503 must be reported.');
        } catch (TransientApiException) {
        }

        self::assertCount(1, $this->sent);
        self::assertTrue($this->logs()->hasWarningThatContains('cannot be sent again'));
    }

    public function testASecondUploadMeansTheFileIsAlreadyThere(): void
    {
        $client = $this->client([new Response(409, [], '{"message":"A file has already been uploaded"}')]);

        try {
            $client->uploadOriginal(self::SUBMISSION_ID, new ManuscriptFile(Utils::streamFor('%PDF'), 'paper.pdf', 4, 'application/pdf'));
            self::fail('A 409 must be reported.');
        } catch (FileAlreadyUploadedException $e) {
            self::assertFalse($e->isRetryable());
            self::assertSame(self::SUBMISSION_ID, $e->submissionId);
        }

        self::assertCount(1, $this->sent);
    }

    public function testRetriesServerErrorsWithExponentialBackoff(): void
    {
        $client = $this->client([new Response(500), new Response(502), new Response(429), new Response(200, [], '{"id":"' . self::SUBMISSION_ID . '","status":"PROCESSING"}')]);

        $submission = $client->getSubmission(self::SUBMISSION_ID);

        self::assertSame(SubmissionStatus::PROCESSING, $submission->status);
        self::assertCount(4, $this->sent);
        // Jitter pinned to 0: 10 s, then doubled
        self::assertSame([10.0, 20.0, 40.0], $this->sleeps);
        self::assertTrue($this->logs()->hasInfoThatContains('retrying'));
    }

    public function testHonoursRetryAfter(): void
    {
        $client = $this->client([
            new Response(429, ['Retry-After' => '3']),
            new Response(503, ['Retry-After' => '600']),
            new Response(200, [], '{"id":"s1","status":"COMPLETE"}'),
        ]);

        $client->getSubmission('s1');

        self::assertSame([3.0, 600.0], $this->sleeps);
    }

    public function testARetryAfterBeyondTenMinutesIsLeftToTheQueueRetries(): void
    {
        // A maintenance window: retrying within 10 minutes would fail again
        $client = $this->client([new Response(503, ['Retry-After' => '3600'])]);

        try {
            $client->getSubmission('s1');
            self::fail('The outage must be reported.');
        } catch (TransientApiException $e) {
            self::assertTrue($e->isRetryable(), 'Messenger retries it within its 8-hour window');
        }

        self::assertSame([], $this->sleeps);
        self::assertCount(1, $this->sent);
        self::assertTrue($this->logs()->hasInfoThatContains('left to the queue retries'));
    }

    public function testGivesUpAfterFiveAttempts(): void
    {
        $client = $this->client(array_fill(0, 5, new Response(503)));

        try {
            $client->getSubmission(self::SUBMISSION_ID);
            self::fail('A transient error must be reported.');
        } catch (TransientApiException $e) {
            self::assertTrue($e->isRetryable());
            self::assertSame(503, $e->httpStatus);
            self::assertSame('GET /submissions/{id}', $e->endpoint);
        }

        self::assertCount(5, $this->sent);
        self::assertCount(4, $this->sleeps);
        $warning = $this->recordContaining('no attempt left');
        self::assertSame(self::SUBMISSION_ID, $warning->context['submission_id']);
        self::assertSame(503, $warning->context['http_status']);
    }

    public function testRetriesTransportErrors(): void
    {
        $client = $this->client([
            new ConnectException('timeout', new Request('GET', 'x'), null, ['errno' => 28]),
            new Response(200, [], '{"submission_id":"s1","status":"PROCESSING"}'),
        ]);

        self::assertFalse($client->getSimilarityReport('s1')->isComplete());
        self::assertCount(2, $this->sent);
    }

    public function testATransportFailureAfterTheRetriesIsTransient(): void
    {
        $client = $this->client(array_fill(0, 5, new ConnectException('refused', new Request('GET', 'x'), null, ['errno' => 7])));

        $this->expectException(TransientApiException::class);

        $client->getFeaturesEnabled();
    }

    /**
     * @dataProvider ambiguousCreationFailureProvider
     */
    public function testAnAmbiguousCreationFailureIsNeverRetried(Response|\Throwable $failure): void
    {
        $client = $this->client([$failure]);

        try {
            $client->createSubmission($this->submissionRequest());
            self::fail('The failure must be reported.');
        } catch (OutcomeUnknownException $e) {
            // Messenger must not create a second, billed submission either
            self::assertFalse($e->isRetryable());
        }

        self::assertCount(1, $this->sent);
    }

    /** @return array<string, array{Response|\Throwable}> */
    public static function ambiguousCreationFailureProvider(): array
    {
        return [
            'server error' => [new Response(500)],
            'gateway timeout' => [new Response(504)],
            'timeout after sending' => [new ConnectException('timeout', new Request('POST', 'x'), null, ['errno' => 28])],
        ];
    }

    public function testARequestGuzzleCannotBuildIsFinalAndNotReportedAsMaybeBilled(): void
    {
        // What Guzzle throws when json_encode refuses the body, before anything is sent
        $client = $this->client([new \GuzzleHttp\Exception\InvalidArgumentException('json_encode error: Malformed UTF-8 characters')]);

        try {
            $client->createSubmission($this->submissionRequest());
            self::fail('The failure must be reported.');
        } catch (RequestRejectedException $e) {
            self::assertNotInstanceOf(OutcomeUnknownException::class, $e);
            self::assertFalse($e->isRetryable());
            self::assertStringContainsString('nothing sent', $e->getMessage());
        }
    }

    public function testRetriesSubmissionCreationWhenTurnitinIsUnavailable(): void
    {
        $client = $this->client([new Response(503), new Response(201, [], '{"id":"s1","status":"CREATED"}')]);

        self::assertSame('s1', $client->createSubmission($this->submissionRequest())->id);
        self::assertCount(2, $this->sent);
    }

    public function testRetriesSubmissionCreationWhenTheConnectionFailed(): void
    {
        $client = $this->client([
            new ConnectException('refused', new Request('POST', 'x'), null, ['errno' => 7]),
            new Response(201, [], '{"id":"s1","status":"CREATED"}'),
        ]);

        self::assertSame('s1', $client->createSubmission($this->submissionRequest())->id);
    }

    public function testACreationNeverSentIsTransient(): void
    {
        $client = $this->client(array_fill(0, 5, new Response(503)));

        $this->expectException(TransientApiException::class);

        $client->createSubmission($this->submissionRequest());
    }

    /**
     * @dataProvider clientErrorProvider
     */
    public function testDoesNotRetryClientErrors(int $status): void
    {
        $client = $this->client([new Response($status, [], '{"message":"debug text"}')]);

        try {
            $client->getSubmission('s1');
            self::fail('The error must be reported.');
        } catch (RequestRejectedException $e) {
            self::assertSame($status, $e->httpStatus);
            self::assertFalse($e->isRetryable());
        }

        self::assertCount(1, $this->sent);
        self::assertSame([], $this->sleeps);
    }

    /** @return array<string, array{int}> */
    public static function clientErrorProvider(): array
    {
        return ['bad request' => [400], 'unauthorized' => [401], 'forbidden' => [403]];
    }

    public function testTheErrorBodyIsLoggedButNeverPutInTheException(): void
    {
        $client = $this->client([new Response(400, [], '{"message":"owner ada@example.org rejected"}')], redacted: false);

        try {
            $client->createSubmission($this->submissionRequest());
            self::fail('A 400 must be reported.');
        } catch (RequestRejectedException $e) {
            self::assertSame('POST /submissions: HTTP 400', $e->getMessage());
        }

        $record = $this->recordContaining('Turnitin call');
        self::assertSame(400, $record->context['http_status']);
        self::assertStringContainsString('rejected', $record->context['error_body']);
        self::assertSame(['Turnitin call'], array_map(static fn(LogRecord $r): string => $r->message, array_values(array_filter($this->logs()->getRecords(), static fn(LogRecord $r): bool => $r->level === Level::Warning))), 'one log line for the failed call');
    }

    public function testMapsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->client([new Response(404)])->getSubmission('s1');
    }

    public function testA451IsAFinalErrorLoggedExplicitly(): void
    {
        $client = $this->client([new Response(451)]);

        try {
            $client->createSubmission($this->submissionRequest());
            self::fail('A 451 must be reported.');
        } catch (EulaRequiredException $e) {
            self::assertFalse($e->isRetryable());
        }

        self::assertCount(1, $this->sent);
        self::assertTrue($this->logs()->hasErrorThatContains('EULA'));
    }

    public function testAnInvalidBodyIsReported(): void
    {
        $client = $this->client([new Response(200, [], '<html>maintenance</html>')]);

        try {
            $client->getSubmission('s1');
            self::fail('An invalid body must be reported.');
        } catch (InvalidResponseException $e) {
            self::assertFalse($e->isRetryable());
            self::assertSame(200, $e->httpStatus);
        }
    }

    /**
     * @dataProvider invalidIdProvider
     */
    public function testRejectsIdsThatWouldChangeThePath(string $id): void
    {
        $client = $this->client([]);

        try {
            $client->getPdfStatus('s1', $id);
            self::fail('The id must be rejected.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame([], $this->sent);
    }

    /** @return array<string, array{string}> */
    public static function invalidIdProvider(): array
    {
        return ['empty' => [''], 'dot segment' => ['..'], 'slash' => ['a/b'], 'query' => ['a?x=1'], 'space' => [' ']];
    }

    public function testDeletesForGood(): void
    {
        $client = $this->client([new Response(200, [], '{"message":"Successfully deleted submission"}')]);

        $client->deleteSubmission(self::SUBMISSION_ID);

        self::assertSame('DELETE', $this->sent[0]->getMethod());
        self::assertSame('hard=true', $this->sent[0]->getUri()->getQuery());
    }

    public function testRequestsTheSimilarityReportAndLogsItsOptions(): void
    {
        $client = $this->client([new Response(202)]);

        $client->requestSimilarityReport(self::SUBMISSION_ID, new SimilarityRequest(submissionAutoExcludes: ['prev']));

        self::assertSame('PUT', $this->sent[0]->getMethod());
        self::assertSame('/api/v1/submissions/' . self::SUBMISSION_ID . '/similarity', $this->sent[0]->getUri()->getPath());
        $body = json_decode($this->sentBodies[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['prev'], $body['generation_settings']['submission_auto_excludes']);
        self::assertSame($body, $this->recordContaining('Requesting a Turnitin similarity report')->context['settings']);
    }

    public function testAReportRequestedTooEarlyIsRetryable(): void
    {
        $client = $this->client([new Response(409, [], '{"message":"Submission has not been completed yet"}')]);

        try {
            $client->requestSimilarityReport(self::SUBMISSION_ID, new SimilarityRequest());
            self::fail('A 409 must be reported.');
        } catch (SubmissionNotReadyException $e) {
            self::assertTrue($e->isRetryable());
        }
    }

    public function testReturnsTheViewerUrlWithoutLoggingIt(): void
    {
        // An opaque token, so that only the client itself can keep it out of the logs
        $viewerUrl = 'https://tenant.turnitin.com/viewer/launch?session=opaque123456';
        $client = $this->client([new Response(200, [], json_encode(['viewer_url' => $viewerUrl], JSON_THROW_ON_ERROR))], redacted: false);

        self::assertSame($viewerUrl, $client->createViewerUrl(self::SUBMISSION_ID, new ViewerLaunchRequest(7, 'fr')));
        $this->assertNoLogContains('opaque123456');
    }

    public function testRequestsThePdf(): void
    {
        $client = $this->client([new Response(200, [], '{"id":"pdf-1"}')]);

        self::assertSame('pdf-1', $client->requestPdf(self::SUBMISSION_ID, 'fr'));
        self::assertSame('{"locale":"fr"}', $this->sentBodies[0]);
    }

    /**
     * @dataProvider pdfStatusProvider
     */
    public function testReadsThePdfStatusFromTheHttpStatus(Response $response, PdfStatus $expected): void
    {
        self::assertSame($expected, $this->client([$response])->getPdfStatus('s1', 'pdf-1'));
        self::assertSame('/api/v1/submissions/s1/similarity/pdf/pdf-1/status', $this->sent[0]->getUri()->getPath());
    }

    /** @return array<string, array{Response, PdfStatus}> */
    public static function pdfStatusProvider(): array
    {
        return [
            'success' => [new Response(200, [], '{"status":"SUCCESS"}'), PdfStatus::SUCCESS],
            'pending' => [new Response(202, [], '{"status":"PENDING"}'), PdfStatus::PENDING],
            'failed' => [new Response(409, [], '{"status":"FAILED"}'), PdfStatus::FAILED],
            'unknown' => [new Response(200, [], '{"status":"ARCHIVED"}'), PdfStatus::UNKNOWN],
        ];
    }

    public function testDownloadsThePdfToAFile(): void
    {
        $this->pdfPath = $this->newPdfPath();
        $client = $this->client([new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-1.7 report')]);

        self::assertSame(15, $client->downloadPdf('s1', 'pdf-1', $this->pdfPath));
        self::assertSame('%PDF-1.7 report', file_get_contents($this->pdfPath));
    }

    public function testARetriedDownloadStartsFromAnEmptyFile(): void
    {
        $this->pdfPath = $this->newPdfPath();
        $client = $this->client([new Response(503, [], str_repeat('x', 100)), new Response(200, [], '%PDF-1.7 report')]);

        $client->downloadPdf('s1', 'pdf-1', $this->pdfPath);

        self::assertSame('%PDF-1.7 report', file_get_contents($this->pdfPath));
    }

    /**
     * @dataProvider failedDownloadProvider
     * @param class-string<TcaApiException> $expected
     */
    public function testRemovesTheFileWhenTheDownloadFails(Response|\Throwable $answer, string $expected): void
    {
        $this->pdfPath = $this->newPdfPath();
        $client = $this->client(array_fill(0, 5, $answer));

        try {
            $client->downloadPdf('s1', 'pdf-1', $this->pdfPath);
            self::fail('The failure must be reported.');
        } catch (TcaApiException $e) {
            self::assertInstanceOf($expected, $e);
        }

        self::assertFileDoesNotExist($this->pdfPath);
    }

    /** @return array<string, array{Response|\Throwable, class-string<TcaApiException>}> */
    public static function failedDownloadProvider(): array
    {
        return [
            'not ready' => [new Response(202, [], '{"status":"PENDING"}'), TransientApiException::class],
            'rendering failed' => [new Response(409, [], '{"status":"FAILED"}'), ConflictException::class],
            'not a PDF' => [new Response(200, ['Content-Type' => 'text/html'], '<html>maintenance</html>'), InvalidResponseException::class],
            'connection lost' => [new ConnectException('reset', new Request('GET', 'x'), null, ['errno' => 56]), TransientApiException::class],
        ];
    }

    public function testNeverOverwritesAFile(): void
    {
        $this->pdfPath = $this->newPdfPath();
        file_put_contents($this->pdfPath, 'existing');

        try {
            $this->client([])->downloadPdf('s1', 'pdf-1', $this->pdfPath);
            self::fail('An existing file must not be overwritten.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame('existing', file_get_contents($this->pdfPath));
        self::assertSame([], $this->sent);
    }

    public function testAMissingDirectoryFailsLocallyWithoutCallingTurnitin(): void
    {
        try {
            $this->client([])->downloadPdf('s1', 'pdf-1', sys_get_temp_dir() . '/tca_missing_' . bin2hex(random_bytes(6)) . '/report.pdf');
            self::fail('A missing directory must be reported.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('not a writable directory', $e->getMessage());
        }

        self::assertSame([], $this->sent);
    }

    public function testRegistersAWebhookWithoutLoggingItsSecret(): void
    {
        $client = $this->client([new Response(201, [], '{"id":"w1","url":"https://manager.episciences.org/tca/webhook","event_types":["SUBMISSION_COMPLETE","SIMILARITY_COMPLETE","PDF_STATUS"]}')], redacted: false);

        $webhook = $client->createWebhook('https://manager.episciences.org/tca/webhook', base64_encode('Turnitin2018'), WebhookEventType::subscribed(), 'Episciences');

        self::assertSame('w1', $webhook->id);
        self::assertSame([
            'url' => 'https://manager.episciences.org/tca/webhook',
            'signing_secret' => base64_encode('Turnitin2018'),
            'event_types' => ['SUBMISSION_COMPLETE', 'SIMILARITY_COMPLETE', 'PDF_STATUS'],
            'description' => 'Episciences',
        ], json_decode($this->sentBodies[0], true, 512, JSON_THROW_ON_ERROR));
        $this->assertNoLogContains(base64_encode('Turnitin2018'));
    }

    public function testListsTheWebhooks(): void
    {
        $client = $this->client([new Response(200, [], '[{"id":"w1","url":"https://a.example/hook","event_types":["SUBMISSION_COMPLETE"]},{"id":"w2","url":"https://b.example/hook","event_types":[]}]')]);

        $webhooks = $client->listWebhooks();

        self::assertCount(2, $webhooks);
        self::assertSame('https://b.example/hook', $webhooks[1]->url);
    }

    public function testLogsEveryAttemptWithoutTheApiKey(): void
    {
        $client = $this->client([new Response(500), new Response(200, ['X-Turnitin-Request-Id' => 'abc'], '{"id":"s1","status":"COMPLETE"}')], redacted: false);

        $client->getSubmission('s1');

        $calls = array_values(array_filter($this->logs()->getRecords(), static fn(LogRecord $r): bool => $r->message === 'Turnitin call'));
        self::assertCount(2, $calls);
        self::assertSame(500, $calls[0]->context['http_status']);
        self::assertSame(200, $calls[1]->context['http_status']);
        self::assertSame(['X-Turnitin-Request-Id' => 'abc'], $calls[1]->context['turnitin_headers']);
        self::assertSame('GET /submissions/{id}', $calls[1]->context['endpoint']);
        self::assertArrayHasKey('duration_ms', $calls[1]->context);
        $this->assertNoLogContains(self::$tcaApiKey);
    }

    /**
     * @param list<Response|\Throwable> $queue
     * @param bool $redacted false to check what the client itself hands to the logger
     */
    private function client(array $queue, bool $redacted = true): Client
    {
        $this->mock = new MockHandler($queue);
        $this->logs = new TestHandler();
        $logger = new Logger('tca', [$this->logs], $redacted ? [new RedactionProcessor([self::$tcaApiKey])] : []);

        $recorder = function (RequestInterface $request, array $options): PromiseInterface {
            $body = $request->getBody();
            $this->sent[] = $request;
            $this->sentPositions[] = $body->tell();
            $this->sentBodies[] = $body->getContents();

            return ($this->mock)($request, $options);
        };

        return Client::create(
            self::tcaConfig(),
            $logger,
            $recorder,
            new RetryPolicy(random: static fn(): float => 0.0),
            function (float $seconds): void {
                $this->sleeps[] = $seconds;
            }
        );
    }

    private function logs(): TestHandler
    {
        self::assertNotNull($this->logs);

        return $this->logs;
    }

    private function recordContaining(string $message): LogRecord
    {
        foreach ($this->logs()->getRecords() as $record) {
            if (str_contains($record->message, $message)) {
                return $record;
            }
        }

        self::fail(sprintf('No log record contains "%s".', $message));
    }

    private function assertNoLogContains(string $needle): void
    {
        foreach ($this->logs()->getRecords() as $record) {
            self::assertStringNotContainsString($needle, json_encode($record->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
    }

    private function newPdfPath(): string
    {
        return sys_get_temp_dir() . '/tca_report_' . bin2hex(random_bytes(6)) . '.pdf';
    }

    private function submissionRequest(): SubmissionRequest
    {
        return new SubmissionRequest(
            42,
            7,
            'A study',
            1234,
            5678,
            'jtcam',
            'JTCAM',
            [new JournalOwner(3, 'Ada', 'Lovelace', 'ada@example.org')],
            new DateTimeImmutable('2026-11-20T10:30:00+01:00'),
            12,
            'Volume 4'
        );
    }
}
