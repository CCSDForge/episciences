<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Messenger;

use Closure;
use DateTimeImmutable;
use Episciences\Tca\Client;
use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Config\JournalSettingsRepository;
use Episciences\Tca\Contract\ManuscriptFile;
use Episciences\Tca\Contract\ManuscriptSourceInterface;
use Episciences\Tca\Contract\ManuscriptTemporarilyUnavailableException;
use Episciences\Tca\Contract\ManuscriptTooLargeException;
use Episciences\Tca\Dto\SubmissionErrorCode;
use Episciences\Tca\Exception\TransientApiException;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Messenger\Handler\CheckSimilarityHandler;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Request\JournalOwner;
use Episciences\Tca\Request\SubmissionRequest;
use Episciences\Tca\Submission\SubmissionRequestBuilder;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * @covers \Episciences\Tca\Messenger\Handler\CheckSimilarityHandler
 * @covers \Episciences\Tca\Messenger\Handler\AbstractTcaHandler
 * @covers \Episciences\Tca\Messenger\Handler\HandlerContext
 * @covers \Episciences\Tca\Messenger\Message\CheckSimilarityMessage
 */
final class CheckSimilarityHandlerTest extends HandlerTestCase
{
    private const string CREATED = '{"id":"' . self::SUBMISSION_ID . '","status":"CREATED"}';

    private ?StreamInterface $manuscript = null;
    private bool $paperExists = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journalSetting(3, JournalSettings::ENABLED, '1');
    }

    public function testAJournalThatSwitchedTheCheckOffMeanwhileBillsNothing(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->db()->update('REVIEW_SETTING', ['VALUE' => '0'], ['RVID = ?' => 3]);

        $this->handle($checkId);

        self::assertSame([], $this->calls(), 'no Turnitin call: nothing billed');
        self::assertSame(SubmissionState::ERROR, $this->stateOf($checkId));
        self::assertSame(SubmissionErrorCode::JOURNAL_DISABLED, $this->checks()->get($checkId)->errorCode);
    }

    public function testCreatesTheSubmissionAndUploadsTheManuscript(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->turnitinAnswers(new Response(201, [], self::CREATED), new Response(202));

        $this->handle($checkId);

        self::assertSame(['POST /api/v1/submissions', 'PUT /api/v1/submissions/' . self::SUBMISSION_ID . '/original'], $this->calls());
        self::assertSame('%PDF-1.7 manuscript', $this->sentBodies[1]);
        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::UPLOADED, $check->state);
        self::assertSame(self::SUBMISSION_ID, $check->submissionId);
        self::assertNull($this->manuscript?->detach(), 'The manuscript stream must be closed');
        // The billed submission is traceable from the log alone, even if the database had failed right after
        $created = array_values(array_filter(
            $this->logs()->getRecords(),
            static fn($record): bool => $record['message'] === 'Turnitin submission created'
        ));
        self::assertCount(1, $created);
        self::assertSame(self::SUBMISSION_ID, $created[0]['context']['submission_id']);
        self::assertSame($checkId, $created[0]['context']['check_id'] ?? null);
    }

    /**
     * @dataProvider finalManuscriptProvider
     */
    public function testAManuscriptThatCannotBeAnalysedEndsTheCheckWithoutCallingTurnitin(?Closure $fetch, string $errorCode): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);

        $this->handle($checkId, $fetch);

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::ERROR, $this->stateOf($checkId));
        self::assertSame($errorCode, $this->checks()->get($checkId)->errorCode);
        self::assertTrue($this->logs()->hasWarningThatContains('Turnitin check ended in error'));
    }

    /** @return array<string, array{Closure|null, string}> */
    public static function finalManuscriptProvider(): array
    {
        return [
            'no analysable file' => [static fn(): ?ManuscriptFile => null, 'MANUSCRIPT_UNAVAILABLE'],
            'too large' => [static fn(): never => throw new ManuscriptTooLargeException(101_000_000), 'MANUSCRIPT_TOO_LARGE'],
        ];
    }

    public function testAnUnreachableRepositoryIsRetriedByMessenger(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);

        try {
            $this->handle($checkId, static fn(): never => throw new ManuscriptTemporarilyUnavailableException('HTTP 503 from Zenodo'));
            self::fail('The failure must reach Messenger.');
        } catch (ManuscriptTemporarilyUnavailableException) {
        }

        self::assertSame(SubmissionState::QUEUED, $this->stateOf($checkId));
        self::assertSame([], $this->calls());
    }

    public function testAPaperThatNoLongerExistsEndsTheCheck(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->paperExists = false;

        $this->handle($checkId);

        self::assertSame(SubmissionState::ERROR, $this->stateOf($checkId));
        self::assertSame([], $this->calls());
        self::assertNull($this->manuscript?->detach());
    }

    /**
     * @dataProvider ambiguousCreationProvider
     */
    public function testACreationWithUnknownOutcomeBlocksTheCheckForAManualCheck(Response|\Throwable $answer): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->turnitinAnswers($answer);

        $this->handle($checkId);

        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::FAILED, $check->state);
        self::assertTrue($check->needsManualCheck());
        self::assertSame(['POST /api/v1/submissions'], $this->calls());
    }

    /** @return array<string, array{Response|\Throwable}> */
    public static function ambiguousCreationProvider(): array
    {
        return [
            'server error' => [new Response(500)],
            'timeout after sending' => [new ConnectException('timeout', new Request('POST', 'x'), null, ['errno' => 28])],
            'unreadable answer' => [new Response(201, [], 'not json')],
        ];
    }

    public function testACreationSurelyNotDoneIsRetriedFromTheStart(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->turnitinAnswers(new Response(503));

        try {
            $this->handle($checkId);
            self::fail('The 503 must reach Messenger.');
        } catch (TransientApiException) {
        }

        self::assertSame(SubmissionState::QUEUED, $this->stateOf($checkId));
    }

    public function testARefusedCreationBlocksTheCheckWithoutManualCheck(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->turnitinAnswers(new Response(400));

        $this->handle($checkId);

        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::FAILED, $check->state);
        self::assertSame(SubmissionState::QUEUED, $check->failedStep);
        self::assertFalse($check->needsManualCheck());
        self::assertSame('POST /submissions: HTTP 400', $check->lastError);
    }

    public function testAMessageInterruptedDuringTheCreationNeverCreatesASecondSubmission(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATING);
        $this->later('PT' . CheckSimilarityHandler::CREATION_TIMEOUT_SECONDS . 'S');

        $this->handle($checkId);

        self::assertSame([], $this->calls());
        self::assertTrue($this->checks()->get($checkId)->needsManualCheck(), 'in CREATING for the whole timeout: interrupted');
        self::assertSame([], $this->bus()->dispatched);
    }

    /** A creation more recent than the timeout may be running on another worker: the message comes back later. */
    public function testAMessageForACheckBeingCreatedIsDeferred(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATING);
        $this->later('PT' . (CheckSimilarityHandler::CREATION_TIMEOUT_SECONDS - 1) . 'S');

        $this->handle($checkId);

        self::assertSame([], $this->calls());
        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::CREATING, $check->state);
        self::assertFalse($check->needsManualCheck());
        $deferred = $this->bus()->dispatched[0] ?? null;
        self::assertInstanceOf(Envelope::class, $deferred);
        self::assertSame(CheckSimilarityHandler::CREATION_TIMEOUT_SECONDS * 1000, $deferred->last(DelayStamp::class)?->getDelay());
        self::assertEquals(new CheckSimilarityMessage($checkId, 5678), $deferred->getMessage());
    }

    /**
     * Two workers: the second message of a check (tca:retry while it was queued) is taken by worker B while worker A
     * waits for POST /submissions. The check is not blocked: A uploads, B's message comes back later and finds the
     * check past this step.
     */
    public function testASecondMessageDuringTheCreationLetsTheFirstWorkerFinish(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->turnitinAnswers(
            function () use ($checkId): Response {
                $this->handle($checkId);

                return new Response(201, [], self::CREATED);
            },
            new Response(202)
        );

        $this->handle($checkId);

        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId));
        self::assertSame(['POST /api/v1/submissions', 'PUT /api/v1/submissions/' . self::SUBMISSION_ID . '/original'], $this->calls());
        $deferred = $this->bus()->dispatched[0] ?? null;
        self::assertInstanceOf(Envelope::class, $deferred, "the second message is put back in the queue");
        self::assertNotNull($deferred->last(DelayStamp::class));

        $this->later('PT' . CheckSimilarityHandler::CREATION_TIMEOUT_SECONDS . 'S');
        $this->handle($checkId);
        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId), 'handled again later: past this step');
    }

    /** The timeout must stay above the longest POST /submissions the client may make, retries included. */
    public function testTheCreationTimeoutCoversTheRetriesOfTheClient(): void
    {
        $longestCreation = RetryPolicy::MAX_ATTEMPTS * (Client::CONNECT_TIMEOUT + Client::TIMEOUT)
            + (RetryPolicy::MAX_ATTEMPTS - 1) * RetryPolicy::MAX_DELAY * (1 + RetryPolicy::JITTER_RATIO);

        self::assertGreaterThan($longestCreation, CheckSimilarityHandler::CREATION_TIMEOUT_SECONDS);
    }

    public function testAResumedCheckUploadsToTheSameSubmission(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $this->turnitinAnswers(new Response(202));

        $this->handle($checkId);

        self::assertSame(['PUT /api/v1/submissions/' . self::SUBMISSION_ID . '/original'], $this->calls());
        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId));
    }

    public function testAFileAlreadyUploadedCountsAsUploaded(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $this->turnitinAnswers(new Response(409));

        $this->handle($checkId);

        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId));
    }

    public function testAFailedUploadKeepsTheSubmissionForTheRetry(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->turnitinAnswers(new Response(201, [], self::CREATED), new Response(503));

        try {
            $this->handle($checkId);
            self::fail('The 503 must reach Messenger.');
        } catch (TransientApiException) {
        }

        self::assertSame(SubmissionState::CREATED, $this->stateOf($checkId));
        self::assertSame(self::SUBMISSION_ID, $this->checks()->get($checkId)->submissionId);
    }

    public function testASubmissionCreatedForAPurgedCheckIsDeleted(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        // Purged by an erasure request while Turnitin was creating the submission
        $this->turnitinAnswers(
            function () use ($checkId): Response {
                $this->checks()->markPurged($checkId);

                return new Response(201, [], self::CREATED);
            },
            new Response(200, [], '{}')
        );

        $this->handle($checkId);

        self::assertSame(['POST /api/v1/submissions', 'DELETE /api/v1/submissions/' . self::SUBMISSION_ID], $this->calls());
        self::assertSame(SubmissionState::PURGED, $this->stateOf($checkId));
        self::assertNull($this->manuscript?->detach());
    }

    public function testACreationThatSucceedsAfterTheCheckWasBlockedIsRecordedNotDeleted(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        // Redelivered to another worker during the creation, which blocked the check for a manual check
        $this->turnitinAnswers(function () use ($checkId): Response {
            $this->checks()->markFailed($checkId, new \RuntimeException('redelivered'));

            return new Response(201, [], self::CREATED);
        });

        $this->handle($checkId);

        self::assertSame(['POST /api/v1/submissions'], $this->calls(), 'The billed submission must not be deleted');
        $check = $this->checks()->get($checkId);
        self::assertSame([self::SUBMISSION_ID, SubmissionState::CREATED], [$check->submissionId, $check->failedStep]);
        self::assertFalse($check->needsManualCheck());
    }

    public function testASubmissionCreatedForACheckResumedMeanwhileIsReportedAsOrphan(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        // Blocked, then forced back to QUEUED by tca:retry --force while this creation was still running
        $this->turnitinAnswers(function () use ($checkId): Response {
            $this->checks()->markFailed($checkId, new \Episciences\Tca\Exception\OutcomeUnknownException('interrupted', 'POST /submissions'));
            $this->checks()->resume($checkId, true);

            return new Response(201, [], self::CREATED);
        });

        $this->handle($checkId);

        self::assertSame(SubmissionState::QUEUED, $this->stateOf($checkId));
        self::assertTrue($this->logs()->hasCriticalThatContains('attached to no check'));
        self::assertSame(self::SUBMISSION_ID, $this->logs()->getRecords()[array_key_last($this->logs()->getRecords())]->context['submission_id']);
    }

    public function testASubmissionLeftWithoutManuscriptIsDeleted(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $this->turnitinAnswers(new Response(200, [], '{}'));

        $this->handle($checkId, static fn(): ?ManuscriptFile => null);

        self::assertSame(['DELETE /api/v1/submissions/' . self::SUBMISSION_ID], $this->calls());
        self::assertSame('MANUSCRIPT_UNAVAILABLE', $this->checks()->get($checkId)->errorCode);
    }

    public function testASubmissionThatCannotBeDeletedIsReportedForAManualCleanup(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $this->turnitinAnswers(new Response(500));

        $this->handle($checkId, static fn(): ?ManuscriptFile => null);

        self::assertSame(SubmissionState::ERROR, $this->stateOf($checkId));
        self::assertTrue($this->logs()->hasCriticalThatContains('NOT deleted'));
    }

    public function testACheckWithoutAuthorAnyMoreIsNotDownloaded(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->paperExists = false;
        $fetched = false;

        $this->handle($checkId, function () use (&$fetched): ?ManuscriptFile {
            $fetched = true;

            return null;
        });

        self::assertFalse($fetched, 'Nothing is downloaded for a check that cannot be submitted');
        self::assertSame(SubmissionState::ERROR, $this->stateOf($checkId));
    }

    public function testAPurgedCheckIsNotStarted(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $builder = $this->builder(function () use ($checkId): void {
            $this->checks()->markPurged($checkId);
        });

        $this->handle($checkId, null, $builder);

        self::assertSame([], $this->calls());
        self::assertNull($this->manuscript?->detach());
    }

    public function testDefersTheMessageInMaintenanceMode(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->maintenance()->turnOn();

        $this->handle($checkId);

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::QUEUED, $this->stateOf($checkId));
        $deferred = $this->bus()->dispatched[0];
        self::assertInstanceOf(Envelope::class, $deferred);
        self::assertSame(600_000, $deferred->last(DelayStamp::class)?->getDelay());
        self::assertInstanceOf(CheckSimilarityMessage::class, $deferred->getMessage());
    }

    public function testIgnoresAnUnknownOrAdvancedCheck(): void
    {
        $advanced = $this->checkInState(SubmissionState::UPLOADED);

        $this->handle(404);
        $this->handle($advanced);

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($advanced));
    }

    public function testRejectsAnInvalidMessage(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CheckSimilarityMessage(0, 5678);
    }

    /**
     * @param (Closure(): ?ManuscriptFile)|null $fetch
     */
    private function handle(int $checkId, ?Closure $fetch = null, ?SubmissionRequestBuilder $builder = null): void
    {
        $fetch ??= function (): ManuscriptFile {
            $this->manuscript = Utils::streamFor('%PDF-1.7 manuscript');

            return new ManuscriptFile($this->manuscript, 'Étude.pdf', 19, 'application/pdf');
        };
        $source = new readonly class ($fetch) implements ManuscriptSourceInterface {
            public function __construct(private Closure $fetch)
            {
            }

            public function fetch(int $docId): ?ManuscriptFile
            {
                return ($this->fetch)();
            }
        };

        $handler = new CheckSimilarityHandler($this->context(), $source, $builder ?? $this->builder(), new JournalSettingsRepository($this->db()));
        $handler(new CheckSimilarityMessage($checkId, 5678));
    }

    /**
     * @param (Closure(): void)|null $sideEffect run while the request is built
     */
    private function builder(?Closure $sideEffect = null): SubmissionRequestBuilder
    {
        $exists = $this->paperExists;

        return new readonly class ($exists, $sideEffect) implements SubmissionRequestBuilder {
            public function __construct(private bool $exists, private ?Closure $sideEffect)
            {
            }

            public function build(SubmissionRecord $check): ?SubmissionRequest
            {
                if ($this->sideEffect instanceof \Closure) {
                    ($this->sideEffect)();
                }

                return $this->exists ? new SubmissionRequest(
                    42,
                    7,
                    'A study',
                    $check->paperId,
                    $check->docId,
                    'jtcam',
                    'JTCAM',
                    [new JournalOwner(3, 'Ada', 'Lovelace', 'ada@example.org')],
                    new DateTimeImmutable('2026-11-20T10:30:00Z')
                ) : null;
            }
        };
    }
}
