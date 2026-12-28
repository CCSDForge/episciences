<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Repository;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Config\JournalSettingsRepository;
use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Dto\SimilarityReport;
use Episciences\Tca\Exception\TransientApiException;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Repository\WebhookEventRepository;
use Episciences\Tca\Repository\WebhookEventStatus;
use Episciences_Paper;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zend_Db_Adapter_Abstract;

/**
 * Scenarios of the Turnitin repositories, played on SQLite (SqliteTcaRepositoryTest, unit suite) and on MySQL 8
 * (MysqlTcaRepositoryTest, integration suite, inside a transaction rolled back after each test).
 *
 * Every paper of these scenarios has a DOCID and PAPERID above ID_OFFSET, so that the MySQL run never meets the rows
 * of the database it runs in, and only those are considered in the assertions.
 */
abstract class TcaRepositoryTestCase extends TestCase
{
    use ChecksInState;

    protected const int ID_OFFSET = 900_000_000;

    private ?Zend_Db_Adapter_Abstract $db = null;
    private ?SubmissionRepository $submissions = null;
    private ?WebhookEventRepository $events = null;
    private ?DateTimeImmutable $now = null;
    /** Makes the webhook bodies of this run unique, whatever the database already holds. */
    private string $nonce = '';

    abstract protected function createAdapter(): Zend_Db_Adapter_Abstract;

    /** Inserts a paper version, with whatever other columns the database requires. */
    abstract protected function insertPaper(int $docId, int $paperId, int $status, ?string $publicationDate): void;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-11-24 10:00:00', new DateTimeZone('UTC'));
        $this->nonce = bin2hex(random_bytes(8));
        $this->db = $this->createAdapter();
        $this->submissions = new SubmissionRepository($this->db, fn(): DateTimeImmutable => $this->now);
        $this->events = new WebhookEventRepository($this->db, fn(): DateTimeImmutable => $this->now);
    }

    // Submissions ------------------------------------------------------------------------------------------------

    public function testCreatesAQueuedCheck(): void
    {
        $record = $this->create(1);

        self::assertSame(SubmissionState::QUEUED, $record->state);
        self::assertSame([self::id(1), self::id(1), 3, 42, 7], [$record->docId, $record->paperId, $record->rvId, $record->ownerUid, $record->submitterUid]);
        self::assertNull($record->submissionId);
        self::assertSame('2026-11-24 10:00:00', $record->createdAt->format('Y-m-d H:i:s'));
        self::assertEquals($record, $this->repo()->get($record->id));
    }

    public function testStoresDatesInUtc(): void
    {
        $this->now = new DateTimeImmutable('2026-11-24 11:00:00', new DateTimeZone('Europe/Paris'));

        self::assertSame('2026-11-24 10:00:00', $this->create(1)->statusChangedAt->format('Y-m-d H:i:s'));
    }

    public function testRejectsInvalidIdentifiers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->repo()->create(0, 1, 1, 1, 1);
    }

    public function testOnlyOneOpenCheckPerVersionEvenWhenRequestedTwice(): void
    {
        $first = $this->create(1);

        // Two tca:submit at once: the database refuses the second one
        self::assertNull($this->repo()->create(self::id(1), self::id(1), 3, 42, 7));
        self::assertTrue($this->repo()->hasOpenCheck(self::id(1)));

        // Blocked checks are resumed with tca:retry, not replaced by a new billed one
        $this->repo()->markFailed($first->id, new RuntimeException('x'));
        self::assertNull($this->repo()->create(self::id(1), self::id(1), 3, 42, 7));

        $this->repo()->resume($first->id);
        $this->repo()->markError($first->id, 'CORRUPT_FILE');
        self::assertFalse($this->repo()->hasOpenCheck(self::id(1)));
        self::assertNotNull($this->repo()->create(self::id(1), self::id(1), 3, 42, 7));
        self::assertFalse($this->repo()->hasOpenCheck(self::id(99)));
    }

    public function testFollowsTheWholeLifecycle(): void
    {
        $id = $this->create(1)->id;

        self::assertTrue($this->repo()->markCreating($id));
        self::assertTrue($this->repo()->markCreated($id, 'sub-1'));
        self::assertTrue($this->repo()->markUploaded($id));
        self::assertTrue($this->repo()->markReportRequested($id));
        self::assertTrue($this->repo()->saveReport($id, $this->report()));
        self::assertTrue($this->repo()->markPdfRequested($id, 'pdf-1'));
        self::assertTrue($this->repo()->markComplete($id, 'pdf-1', 'tca/report.pdf'));

        $record = $this->repo()->get($id);
        self::assertSame(SubmissionState::COMPLETE, $record->state);
        self::assertContains($record->state, SubmissionState::finalStates());
        self::assertSame('sub-1', $record->submissionId);
        self::assertSame(15.5, $record->overallMatchPercentage);
        self::assertSame(12.0, $record->internetMatchPercentage);
        self::assertNull($record->submittedWorksMatchPercentage);
        self::assertSame(193, $record->topSourceLargestMatchedWordCount);
        self::assertSame('Revue « test » – été', $record->topMatches[0]->name);
        self::assertSame('2017-11-06 19:14:45', $record->timeGenerated?->format('Y-m-d H:i:s'));
        self::assertSame(['pdf-1', 'tca/report.pdf'], [$record->pdfId, $record->pdfPath]);
        self::assertEquals($record, $this->repo()->findBySubmissionId('sub-1'));
    }

    public function testAStepAlreadyDoneOrNotYetPossibleChangesNothing(): void
    {
        $id = $this->checkInState(1, SubmissionState::UPLOADED);

        self::assertTrue($this->repo()->markReportRequested($id));
        // A re-sent SUBMISSION_COMPLETE, or polling crossing the webhook
        self::assertFalse($this->repo()->markReportRequested($id));
        // Steps cannot be skipped nor undone
        self::assertFalse($this->repo()->markCreated($id, 'sub-2'));
        self::assertFalse($this->repo()->markUploaded($id));
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->repo()->get($id)->state);
    }

    public function testWebhooksMayOvertakeTheWorker(): void
    {
        // SUBMISSION_COMPLETE before the worker recorded the upload
        $submitted = $this->checkInState(1, SubmissionState::CREATED);
        self::assertTrue($this->repo()->markReportRequested($submitted));
        self::assertFalse($this->repo()->markUploaded($submitted));

        // SIMILARITY_COMPLETE before the worker recorded the report request
        $reported = $this->checkInState(2, SubmissionState::UPLOADED);
        self::assertTrue($this->repo()->saveReport($reported, $this->report()));
        self::assertTrue($this->repo()->markPdfRequested($reported, 'pdf-2'));
        self::assertFalse($this->repo()->markReportRequested($reported));

        // PDF_STATUS before the worker recorded the PDF request
        $rendered = $this->checkInState(3, SubmissionState::REPORT_REQUESTED);
        self::assertTrue($this->repo()->markComplete($rendered, 'pdf-3', 'tca/3.pdf'));
        self::assertFalse($this->repo()->markPdfRequested($rendered, 'pdf-3'));
        self::assertSame('pdf-3', $this->repo()->get($rendered)->pdfId);
    }

    public function testOnlyANewerReportReplacesTheScores(): void
    {
        $id = $this->completeCheck(1);

        // The same SIMILARITY_COMPLETE from the webhook and from polling: no second PDF
        self::assertFalse($this->repo()->saveReport($id, $this->report()));
        self::assertFalse($this->repo()->saveReport($id, $this->report(['time_generated' => '2017-11-06T19:00:00Z'])));
        self::assertSame(SubmissionState::COMPLETE, $this->repo()->get($id)->state);

        // A regenerated report: back to REPORT_REQUESTED, the PDF of the previous report forgotten
        self::assertTrue($this->repo()->saveReport($id, $this->report(['overall_match_percentage' => 3, 'time_generated' => '2017-11-07T08:00:00Z'])));
        $record = $this->repo()->get($id);
        self::assertSame(3.0, $record->overallMatchPercentage);
        self::assertSame(SubmissionState::REPORT_REQUESTED, $record->state);
        self::assertNull($record->pdfId);
        self::assertSame('report.pdf', $record->pdfPath, 'The archived PDF stays until the new one replaces it');
        self::assertTrue($this->repo()->markPdfRequested($id, 'pdf-regenerated'));
    }

    public function testANewerReportWhileThePdfIsPendingDropsThatPdf(): void
    {
        $id = $this->checkInState(1, SubmissionState::PDF_REQUESTED);
        $this->repo()->saveReport($id, $this->report());

        self::assertTrue($this->repo()->saveReport($id, $this->report(['time_generated' => '2017-11-07T08:00:00Z'])));
        self::assertSame([SubmissionState::REPORT_REQUESTED, null], [$this->repo()->get($id)->state, $this->repo()->get($id)->pdfId]);
    }

    public function testAReportOverwritingTheWorkerKeepsItsState(): void
    {
        $id = $this->checkInState(1, SubmissionState::UPLOADED);

        self::assertTrue($this->repo()->saveReport($id, $this->report()));
        self::assertSame(SubmissionState::UPLOADED, $this->repo()->get($id)->state);
    }

    public function testAPdfIsNoLongerRequestedFromAFinalState(): void
    {
        self::assertFalse($this->repo()->markPdfRequested($this->completeCheck(1), 'pdf-other'));
    }

    public function testAFailedRenderingResumesWithANewPdfRequest(): void
    {
        $id = $this->checkInState(1, SubmissionState::PDF_REQUESTED);

        self::assertTrue($this->repo()->markPdfFailed($id));
        $record = $this->repo()->get($id);
        self::assertSame([SubmissionState::FAILED, SubmissionState::REPORT_REQUESTED, null], [$record->state, $record->failedStep, $record->pdfId]);
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->repo()->resume($id));
        self::assertFalse($this->repo()->markPdfFailed($this->completeCheck(2)));
    }

    public function testALateCreationMakesTheBlockedCheckResumable(): void
    {
        $id = $this->checkInState(1, SubmissionState::CREATING);
        $this->repo()->markFailed($id, new RuntimeException('redelivered while creating'));

        self::assertTrue($this->repo()->recordLateCreation($id, 'late-sub'));
        $record = $this->repo()->get($id);
        self::assertSame(['late-sub', SubmissionState::CREATED], [$record->submissionId, $record->failedStep]);
        self::assertFalse($record->needsManualCheck());
        self::assertSame(SubmissionState::CREATED, $this->repo()->resume($id));
        self::assertFalse($this->repo()->recordLateCreation($id, 'other'));
    }

    public function testAReportWithoutGenerationTimeIsStoredOnce(): void
    {
        $id = $this->checkInState(1, SubmissionState::REPORT_REQUESTED);

        self::assertTrue($this->repo()->saveReport($id, $this->report(['time_generated' => null])));
        self::assertFalse($this->repo()->saveReport($id, $this->report(['time_generated' => null])));
    }

    public function testScoresCannotBeStoredBeforeTheUpload(): void
    {
        self::assertFalse($this->repo()->saveReport($this->checkInState(1, SubmissionState::CREATED), $this->report()));
    }

    public function testAFailedPdfRenderingIsRequestedAgain(): void
    {
        $id = $this->checkInState(1, SubmissionState::REPORT_REQUESTED);
        $this->repo()->markPdfRequested($id, 'pdf-failed');

        self::assertFalse($this->repo()->markPdfRequested($id, 'pdf-failed'));
        self::assertTrue($this->repo()->markPdfRequested($id, 'pdf-again'));
        self::assertSame('pdf-again', $this->repo()->get($id)->pdfId);
    }

    public function testAFailedCheckResumesWhereItStopped(): void
    {
        $id = $this->checkInState(1, SubmissionState::CREATED);
        $secret = 'https://tenant.turnitin.com/x?token=abc ada@example.org';

        self::assertTrue($this->repo()->markFailed($id, new TransientApiException($secret, 'PUT /submissions/{id}/original', 503)));
        $failed = $this->repo()->get($id);
        self::assertSame(SubmissionState::FAILED, $failed->state);
        self::assertSame(SubmissionState::CREATED, $failed->failedStep);
        self::assertSame('PUT /submissions/{id}/original: HTTP 503', $failed->lastError);
        self::assertFalse($failed->needsManualCheck());
        self::assertFalse($this->repo()->markFailed($id, new RuntimeException('again')));

        self::assertSame(SubmissionState::CREATED, $this->repo()->resume($id));
        $resumed = $this->repo()->get($id);
        self::assertSame(SubmissionState::CREATED, $resumed->state);
        self::assertNull($resumed->failedStep);
        self::assertNull($resumed->lastError);
        self::assertNull($this->repo()->resume($id));
    }

    public function testTheFailureReasonNeverQuotesTheExceptionMessage(): void
    {
        $id = $this->create(1)->id;

        $this->repo()->markFailed($id, new RuntimeException('owner ada@example.org'));

        self::assertSame('RuntimeException', $this->repo()->get($id)->lastError);
        self::assertSame('GET /submissions/{id}: no answer', SubmissionRepository::reason(new TransientApiException('x', 'GET /submissions/{id}')));
    }

    public function testACreationWithUnknownOutcomeIsOnlyResumedWhenForced(): void
    {
        $id = $this->create(1)->id;
        $this->repo()->markCreating($id);
        $this->repo()->markFailed($id, new TransientApiException('timeout', 'POST /submissions'));

        $record = $this->repo()->get($id);
        self::assertTrue($record->needsManualCheck());
        self::assertSame([$id], $this->ids($this->repo()->blocked(100)));

        // Turnitin may have billed a submission whose id was never received
        self::assertNull($this->repo()->resume($id));
        self::assertSame(SubmissionState::FAILED, $this->repo()->get($id)->state);

        // Once the Turnitin console was checked, the creation starts over
        self::assertSame(SubmissionState::QUEUED, $this->repo()->resume($id, force: true));
        self::assertSame(SubmissionState::QUEUED, $this->repo()->get($id)->state);
    }

    public function testAFinalErrorClearsTheBlockedState(): void
    {
        $id = $this->create(1)->id;
        $this->repo()->markFailed($id, new RuntimeException('x'));

        self::assertTrue($this->repo()->markError($id, 'MANUSCRIPT_UNAVAILABLE'));
        self::assertFalse($this->repo()->markError($id, 'PROCESSING_ERROR'));

        $record = $this->repo()->get($id);
        self::assertSame(SubmissionState::ERROR, $record->state);
        self::assertSame('MANUSCRIPT_UNAVAILABLE', $record->errorCode);
        self::assertNull($record->failedStep);
        self::assertNull($record->lastError);
    }

    public function testAFinalCheckCannotBeBlocked(): void
    {
        $id = $this->completeCheck(1);

        self::assertFalse($this->repo()->markFailed($id, new RuntimeException('late')));
        self::assertFalse($this->repo()->markStalled($id));
        self::assertNull($this->repo()->resume($id));
    }

    public function testTheLatestCheckIsTheCurrentOne(): void
    {
        $first = $this->create(1)->id;
        $this->repo()->markError($first, 'CORRUPT_FILE');
        $second = $this->create(1)->id;

        self::assertSame($second, $this->repo()->latestForDocId(self::id(1))?->id);
        self::assertNull($this->repo()->latestForDocId(self::id(99)));
    }

    public function testListsTheEarlierChecksToExclude(): void
    {
        $this->checkWithSubmission(10, 1, 'v1');
        $this->checkWithSubmission(11, 1, 'v2-first');
        $this->checkWithSubmission(13, 1, 'v4');
        $this->checkWithSubmission(20, 2, 'other-paper');
        $purged = $this->checkWithSubmission(9, 1, 'v0');
        $this->repo()->markPurged($purged, 'v0');
        // Never processed by Turnitin: nothing can match it
        $failed = $this->repo()->create(self::id(8), self::id(1), 1, 42, 7);
        self::assertNotNull($failed);
        $this->repo()->markCreating($failed->id);
        $this->repo()->markCreated($failed->id, 'v-failed');
        $this->repo()->markError($failed->id, 'PROCESSING_ERROR');
        $current = $this->repo()->create(self::id(11), self::id(1), 1, 1, 1);
        self::assertNotNull($current);

        self::assertSame(['v1', 'v2-first'], $this->repo()->previousSubmissionIds($current));
    }

    public function testFindsTheChecksDueForPolling(): void
    {
        $uploaded = $this->checkInState(1, SubmissionState::UPLOADED);
        $this->now = $this->now->modify('+20 minutes');
        $recent = $this->checkInState(2, SubmissionState::REPORT_REQUESTED);
        $this->checkInState(3, SubmissionState::QUEUED);
        $this->now = $this->now->modify('+15 minutes');

        self::assertSame([$uploaded], $this->ids($this->repo()->dueForPolling(new DateInterval('PT30M'), 1000)));

        // Polled: not due again for 30 minutes
        self::assertTrue($this->repo()->markPolled($uploaded));
        self::assertSame([], $this->ids($this->repo()->dueForPolling(new DateInterval('PT30M'), 1000)));

        $this->now = $this->now->modify('+31 minutes');
        self::assertSame([$uploaded, $recent], $this->ids($this->repo()->dueForPolling(new DateInterval('PT30M'), 1000)));
    }

    public function testFindsTheChecksWithoutProgress(): void
    {
        $awaiting = $this->checkInState(1, SubmissionState::PDF_REQUESTED);
        $lost = $this->checkInState(2, SubmissionState::QUEUED);
        $this->now = $this->now->modify('+9 hours');

        self::assertSame([], $this->ids($this->repo()->stuckSince(SubmissionState::awaitingWebhook(), new DateInterval('PT48H'), 1000)));
        self::assertSame([$lost], $this->ids($this->repo()->stuckSince(SubmissionState::beforeTurnitinProcessing(), new DateInterval('PT8H'), 1000)));

        $this->now = $this->now->modify('+40 hours');
        self::assertSame([$awaiting], $this->ids($this->repo()->stuckSince(SubmissionState::awaitingWebhook(), new DateInterval('PT48H'), 1000)));

        self::assertTrue($this->repo()->markStalled($awaiting));
        self::assertTrue($this->repo()->markStalled($lost));
        self::assertSame(SubmissionState::PDF_REQUESTED, $this->repo()->get($awaiting)->failedStep);
        self::assertSame([$awaiting, $lost], $this->ids($this->repo()->blocked(1000)));
        self::assertSame(SubmissionState::PDF_REQUESTED, $this->repo()->resume($awaiting));
    }

    public function testDoesNotStallACheckThatMovedOnSinceItWasPolled(): void
    {
        $id = $this->checkInState(1, SubmissionState::REPORT_REQUESTED);
        // The worker handles SIMILARITY_COMPLETE while the poller waits for Turnitin
        $this->repo()->saveReport($id, $this->report());
        $this->repo()->markPdfRequested($id, 'pdf-' . self::id(1));

        self::assertFalse($this->repo()->markStalled($id, SubmissionState::REPORT_REQUESTED));
        self::assertSame(SubmissionState::PDF_REQUESTED, $this->repo()->get($id)->state);
        self::assertTrue($this->repo()->markStalled($id, SubmissionState::PDF_REQUESTED));
    }

    public function testRetentionFollowsTheStatusOfThePaper(): void
    {
        $fiveYearsAgo = $this->now->modify('-5 years');
        // Published six years ago, with an obsolete first version: both checks are due
        $publishedV1 = $this->paperCheck(1, 1, Episciences_Paper::STATUS_OBSOLETE, null);
        $publishedV2 = $this->paperCheck(2, 1, Episciences_Paper::STATUS_PUBLISHED, '2020-01-01 00:00:00');
        // Published recently, although checked long ago: kept
        $this->paperCheck(3, 3, Episciences_Paper::STATUS_PUBLISHED, '2025-06-01 00:00:00');
        // Published without a date: kept
        $this->paperCheck(4, 4, Episciences_Paper::STATUS_PUBLISHED, null);
        // Refused six years ago: due
        $refused = $this->paperCheck(5, 5, Episciences_Paper::STATUS_REFUSED, null);
        // Still under review, with an obsolete first version: never purged
        $this->paperCheck(6, 6, Episciences_Paper::STATUS_OBSOLETE, null);
        $this->paperCheck(7, 6, Episciences_Paper::STATUS_SUBMITTED, null);
        // Paper gone from PAPERS: the check date counts
        $this->now = new DateTimeImmutable('2020-06-01 00:00:00', new DateTimeZone('UTC'));
        $gone = $this->create(8)->id;

        $this->now = new DateTimeImmutable('2026-11-24 10:00:00', new DateTimeZone('UTC'));
        self::assertSame([$publishedV1, $publishedV2, $refused, $gone], $this->ids($this->repo()->dueForRetentionPurge($fiveYearsAgo, 1000)));

        $this->repo()->markPurged($publishedV1);
        self::assertSame([$publishedV2, $refused, $gone], $this->ids($this->repo()->dueForRetentionPurge($fiveYearsAgo, 1000)));
    }

    public function testPurgingKeepsANonNominativeTrail(): void
    {
        $id = $this->completeCheck(1);
        // Blocked afterwards by a later regeneration that failed
        $this->repo()->saveReport($id, $this->report(['time_generated' => '2017-11-07T08:00:00Z']));
        $this->repo()->markPdfRequested($id, 'pdf-2');
        $this->repo()->markFailed($id, new RuntimeException('x'));

        self::assertFalse($this->repo()->markPurged($id), 'not the submission the purge deleted');
        self::assertFalse($this->repo()->markPurged($id, 'another-submission'));
        self::assertTrue($this->repo()->markPurged($id, 'sub-' . self::id(1)));
        self::assertFalse($this->repo()->markPurged($id, 'sub-' . self::id(1)));

        $record = $this->repo()->get($id);
        self::assertSame(SubmissionState::PURGED, $record->state);
        self::assertSame([self::id(1), self::id(1), 'sub-' . self::id(1), 'pdf-2'], [$record->docId, $record->paperId, $record->submissionId, $record->pdfId]);
        self::assertSame(
            [null, null, null, null, null, null, null, null, null, null, []],
            [
                $record->ownerUid, $record->submitterUid, $record->failedStep, $record->lastError,
                $record->overallMatchPercentage, $record->internetMatchPercentage, $record->publicationMatchPercentage,
                $record->submittedWorksMatchPercentage, $record->topSourceLargestMatchedWordCount, $record->pdfPath,
                $record->topMatches,
            ]
        );
        self::assertSame('2026-11-24 10:00:00', $record->purgedAt?->format('Y-m-d H:i:s'));
    }

    public function testFindsTheChecksToEraseAndAnonymizesEditors(): void
    {
        $byAuthor = $this->repo()->create(self::id(10), self::id(10), 1, 4242, 7)?->id;
        $byEditor = $this->repo()->create(self::id(11), self::id(11), 1, 50, 4242)?->id;
        $purged = $this->repo()->create(self::id(12), self::id(12), 1, 4242, 7)?->id;
        $this->repo()->markPurged((int)$purged);

        $otherVersion = $this->repo()->create(self::id(13), self::id(10), 1, 60, 7)?->id;

        self::assertSame([$byAuthor], $this->ids($this->repo()->forErasure(ownerUid: 4242)));
        self::assertSame([$byAuthor, $otherVersion], $this->ids($this->repo()->forErasure(docId: self::id(13))), 'every version of the paper');
        self::assertSame([], $this->repo()->forErasure(docId: self::id(99)));
        self::assertSame([$purged], $this->ids($this->repo()->forErasure(docId: self::id(12))), 'a purge by paper can finish an incomplete one');

        self::assertSame(1, $this->repo()->anonymizeSubmitter(4242));
        self::assertNull($this->repo()->get((int)$byEditor)->submitterUid);
        self::assertSame(50, $this->repo()->get((int)$byEditor)->ownerUid);
    }

    public function testAnErasureByTheDocidOfAVersionNeverCheckedFindsThePaper(): void
    {
        $this->insertPaper(self::id(20), self::id(20), 0, null);
        $this->insertPaper(self::id(21), self::id(20), 0, null);
        $checked = $this->repo()->create(self::id(20), self::id(20), 1, 42, 7)?->id;

        self::assertSame([$checked], $this->ids($this->repo()->forErasure(docId: self::id(21))));
    }

    public function testErasureNeedsExactlyOneCriterion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->repo()->forErasure(1, 1);
    }

    public function testALateReportOfAClosedCheckNeverCollidesWithTheOpenCheckOfTheVersion(): void
    {
        $closed = $this->completeCheck(1);
        $open = $this->repo()->create(self::id(1), self::id(1), 1, 42, 7);
        self::assertNotNull($open);

        self::assertFalse($this->repo()->saveReport($closed, $this->report(['time_generated' => '2030-01-01T00:00:00Z'])));
        self::assertSame(SubmissionState::COMPLETE, $this->repo()->get($closed)->state);
        self::assertSame(SubmissionState::QUEUED, $this->repo()->get($open->id)->state);
    }

    public function testAnUnusualTurnitinErrorCodeStillEndsTheCheck(): void
    {
        $id = (int)$this->repo()->create(self::id(1), self::id(1), 1, 42, 7)?->id;

        self::assertTrue($this->repo()->markError($id, str_repeat('VERY_LONG_', 6) . "é\n"));
        self::assertSame(substr(str_repeat('VERY_LONG_', 6), 0, 40), $this->repo()->get($id)->errorCode);
        self::assertSame('UNKNOWN', SubmissionRepository::storableErrorCode('ééé'));
        self::assertSame('CANNOT_EXTRACT_TEXT', SubmissionRepository::storableErrorCode('CANNOT_EXTRACT_TEXT'));
    }

    public function testGetFailsOnAnUnknownId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->repo()->get(PHP_INT_MAX);
    }

    // Webhook events ---------------------------------------------------------------------------------------------

    public function testRecordsAWebhookEventAsReceived(): void
    {
        $body = $this->body('a');

        $event = $this->events()->record('SUBMISSION_COMPLETE', 'sub-1', $body);

        self::assertTrue($event->isNew);
        self::assertTrue($event->needsDispatch());
        $row = $this->db()->fetchRow($this->db()->select()->from('tca_webhook_events')->where('id = ?', $event->id));
        self::assertIsArray($row);
        self::assertSame(hash('sha256', $body), $row['body_sha256']);
        self::assertSame('RECEIVED', $row['status']);
        self::assertSame('2026-11-24 10:00:00', $row['received_at']);
    }

    public function testRecognizesAReSentEvent(): void
    {
        $body = $this->body('a');
        $first = $this->events()->record('SUBMISSION_COMPLETE', 'sub-1', $body);

        // Re-sent after the endpoint failed to dispatch it: still to be dispatched
        $again = $this->events()->record('SUBMISSION_COMPLETE', 'sub-1', $body);
        self::assertSame([$first->id, false, true], [$again->id, $again->isNew, $again->needsDispatch()]);

        // Re-sent while its message waits in the queue (the 201 got lost): acknowledged only
        $this->events()->markQueued($first->id);
        $queued = $this->events()->record('SUBMISSION_COMPLETE', 'sub-1', $body);
        self::assertSame([WebhookEventStatus::QUEUED, false], [$queued->status, $queued->needsDispatch()]);

        // Re-sent after it was handled: acknowledged only
        $this->events()->markProcessed($first->id);
        $this->events()->markQueued($first->id);
        self::assertSame(WebhookEventStatus::PROCESSED, $this->events()->record('SUBMISSION_COMPLETE', 'sub-1', $body)->status, 'markQueued() never goes back');
        $handled = $this->events()->record('SUBMISSION_COMPLETE', 'sub-1', $body);
        self::assertSame([false, WebhookEventStatus::PROCESSED, false], [$handled->isNew, $handled->status, $handled->needsDispatch()]);
    }

    public function testAnyByteMakesANewEvent(): void
    {
        // A regenerated report differs by its time_generated, hence by its hash
        $this->events()->record('SIMILARITY_COMPLETE', 's1', $this->body('generated at 10:00'));

        self::assertTrue($this->events()->record('SIMILARITY_COMPLETE', 's1', $this->body('generated at 11:00'))->isNew);
    }

    public function testRejectsABodyThatIsNotJson(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->events()->record('SUBMISSION_COMPLETE', null, '<html>');
    }

    public function testCropsALongUnknownEventType(): void
    {
        $event = $this->events()->record(str_repeat('NEW_EVENT_', 10), null, $this->body('a'));

        self::assertSame(40, strlen((string)$this->db()->fetchOne($this->db()->select()->from('tca_webhook_events', ['event_type'])->where('id = ?', $event->id))));
    }

    public function testTracksTheProcessing(): void
    {
        $processed = $this->events()->record('SUBMISSION_COMPLETE', 's1', $this->body('1'))->id;
        $ignored = $this->events()->record('GROUP_ATTACHMENT_COMPLETE', null, $this->body('2'))->id;
        $failed = $this->events()->record('PDF_STATUS', 's1', $this->body('3'))->id;
        $this->now = $this->now->modify('+5 seconds');

        $this->events()->markProcessed($processed);
        $this->events()->markIgnored($ignored);
        $this->events()->markFailed($failed);

        $rows = $this->db()->fetchPairs($this->db()->select()->from('tca_webhook_events', ['id', 'status'])->where('id IN (?)', [$processed, $ignored, $failed])->order('id ASC'));
        self::assertSame(['PROCESSED', 'IGNORED', 'FAILED'], array_values($rows));
        self::assertSame('2026-11-24 10:00:05', $this->db()->fetchOne($this->db()->select()->from('tca_webhook_events', ['processed_at'])->where('id = ?', $processed)));
    }

    public function testDeletesTheEventsOfAPurgedSubmission(): void
    {
        $this->events()->record('SUBMISSION_COMPLETE', 'sub-erased', $this->body('1'));
        $this->events()->record('SIMILARITY_COMPLETE', 'sub-erased', $this->body('2'));
        $kept = $this->events()->record('SUBMISSION_COMPLETE', 'sub-kept', $this->body('3'));

        self::assertSame(2, $this->events()->deleteForSubmission('sub-erased'));
        self::assertFalse($this->events()->record('SUBMISSION_COMPLETE', 'sub-kept', $this->body('3'))->isNew);
        self::assertSame($kept->id, $this->events()->record('SUBMISSION_COMPLETE', 'sub-kept', $this->body('3'))->id);
    }

    public function testPurgesTheEventsOlderThanTwelveMonths(): void
    {
        $this->now = new DateTimeImmutable('2025-11-01 00:00:00', new DateTimeZone('UTC'));
        $this->events()->record('SUBMISSION_COMPLETE', 's1', $this->body('old'));
        $this->now = new DateTimeImmutable('2025-12-01 00:00:00', new DateTimeZone('UTC'));
        $kept = $this->events()->record('SUBMISSION_COMPLETE', 's1', $this->body('recent'));

        $this->events()->purgeReceivedBefore(new DateTimeImmutable('2025-11-24 10:00:00', new DateTimeZone('UTC')));

        self::assertFalse($this->events()->record('SUBMISSION_COMPLETE', 's1', $this->body('recent'))->isNew);
        self::assertSame($kept->id, $this->events()->record('SUBMISSION_COMPLETE', 's1', $this->body('recent'))->id);
        self::assertTrue($this->events()->record('SUBMISSION_COMPLETE', 's1', $this->body('old'))->isNew);
    }

    public function testTheCurrentCheckOfEachVersionOfAPageIsReadAtOnce(): void
    {
        $first = $this->repo()->create(self::id(1), self::id(1), self::id(3), 42, 7);
        self::assertNotNull($first);
        $this->repo()->markError($first->id, 'CORRUPT_FILE');
        $second = $this->repo()->create(self::id(1), self::id(1), self::id(3), 42, 7);
        $other = $this->repo()->create(self::id(2), self::id(2), self::id(3), 42, 7);
        self::assertNotNull($second);
        self::assertNotNull($other);

        $latest = $this->repo()->latestForDocIds([self::id(1), self::id(2), self::id(9)]);
        ksort($latest);

        self::assertSame([self::id(1) => $second->id, self::id(2) => $other->id], array_map(static fn(SubmissionRecord $check): int => $check->id, $latest));
        self::assertSame([], $this->repo()->latestForDocIds([]));
        self::assertTrue($this->repo()->journalHasChecks(self::id(3)));
        self::assertFalse($this->repo()->journalHasChecks(self::id(4)));
    }

    public function testTheJournalSettingsAreThoseOfOneJournal(): void
    {
        $journal = self::id(3);
        $other = self::id(4);
        $this->db()->insert('REVIEW_SETTING', ['RVID' => $journal, 'SETTING' => JournalSettings::ENABLED, 'VALUE' => '1']);
        $this->db()->insert('REVIEW_SETTING', ['RVID' => $journal, 'SETTING' => JournalSettings::EXCLUDE_SMALL_MATCHES, 'VALUE' => '15']);
        $this->db()->insert('REVIEW_SETTING', ['RVID' => $journal, 'SETTING' => 'requiredReviewers', 'VALUE' => '1']);
        $this->db()->insert('REVIEW_SETTING', ['RVID' => $other, 'SETTING' => JournalSettings::ADD_TO_INDEX, 'VALUE' => '1']);
        $repository = new JournalSettingsRepository($this->db());

        $settings = $repository->forJournal($journal);

        self::assertTrue($settings->enabled);
        self::assertSame(15, $settings->viewSettings->excludeSmallMatches);
        self::assertFalse($settings->addToIndex, 'the settings of another journal are not read');
        self::assertFalse($repository->forJournal(self::id(5))->enabled, 'never saved: off');
    }

    // Helpers ----------------------------------------------------------------------------------------------------

    protected static function id(int $n): int
    {
        return self::ID_OFFSET + $n;
    }

    protected function db(): Zend_Db_Adapter_Abstract
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    protected function repo(): SubmissionRepository
    {
        self::assertNotNull($this->submissions);

        return $this->submissions;
    }

    protected function events(): WebhookEventRepository
    {
        self::assertNotNull($this->events);

        return $this->events;
    }

    protected function create(int $n): SubmissionRecord
    {
        $record = $this->repo()->create(self::id($n), self::id($n), 3, 42, 7);
        self::assertNotNull($record);

        return $record;
    }

    /**
     * Ids of the records of these scenarios, in order.
     *
     * @param list<SubmissionRecord> $records
     * @return list<int>
     */
    protected function ids(array $records): array
    {
        return array_values(array_map(
            static fn(SubmissionRecord $r): int => $r->id,
            array_filter($records, static fn(SubmissionRecord $r): bool => $r->docId > self::ID_OFFSET)
        ));
    }

    /** A check moved straight to the given state, through the real transitions. */
    private function checkInState(int $n, SubmissionState $state): int
    {
        $id = $this->create($n)->id;
        self::advance($this->repo(), $id, $state, 'sub-' . self::id($n), 'pdf-' . self::id($n));

        return $id;
    }

    private function completeCheck(int $n): int
    {
        $id = $this->checkInState($n, SubmissionState::REPORT_REQUESTED);
        $this->repo()->saveReport($id, $this->report());
        $this->repo()->markPdfRequested($id, 'pdf-' . self::id($n));
        $this->repo()->markComplete($id, 'pdf-' . self::id($n), 'report.pdf');

        return $id;
    }

    private function checkWithSubmission(int $docN, int $paperN, string $submissionId): int
    {
        $record = $this->repo()->create(self::id($docN), self::id($paperN), 1, 42, 7);
        self::assertNotNull($record);
        $this->repo()->markCreating($record->id);
        $this->repo()->markCreated($record->id, $submissionId);
        // Closed (complete), so that the next check of the same version can be created
        $this->repo()->markUploaded($record->id);
        $this->repo()->markReportRequested($record->id);
        $this->repo()->markPdfRequested($record->id, 'pdf-' . $docN);
        self::assertTrue($this->repo()->markComplete($record->id, 'pdf-' . $docN, 'tca/report.pdf'));

        return $record->id;
    }

    /** A check made six years ago of the version $docN of paper $paperN, in the given status. */
    private function paperCheck(int $docN, int $paperN, int $paperStatus, ?string $publicationDate): int
    {
        $this->insertPaper(self::id($docN), self::id($paperN), $paperStatus, $publicationDate);
        $this->now = new DateTimeImmutable('2020-06-01 00:00:00', new DateTimeZone('UTC'));
        $record = $this->repo()->create(self::id($docN), self::id($paperN), 1, 1, 1);
        self::assertNotNull($record);

        return $record->id;
    }

    private function body(string $marker): string
    {
        return json_encode(['id' => 'sub-' . self::ID_OFFSET, 'marker' => $marker, 'nonce' => $this->nonce], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $overrides */
    private function report(array $overrides = []): SimilarityReport
    {
        return SimilarityReport::fromPayload(new Payload(array_replace([
            'submission_id' => 'sub-1',
            'status' => 'COMPLETE',
            'overall_match_percentage' => 15.5,
            'internet_match_percentage' => 12,
            'publication_match_percentage' => 10,
            'submitted_works_match_percentage' => null,
            'top_source_largest_matched_word_count' => 193,
            'time_requested' => '2017-11-06T19:14:31.828Z',
            'time_generated' => '2017-11-06T19:14:45.993Z',
            'top_matches' => [['percentage' => 100.0, 'submission_id' => '883f', 'source_type' => 'SUBMITTED_WORK', 'name' => 'Revue « test » – été']],
        ], $overrides)));
    }
}
