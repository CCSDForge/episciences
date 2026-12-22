<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Operations;

use Episciences\Tca\Exception\OutcomeUnknownException;
use Episciences\Tca\Operations\CheckPurger;
use Episciences\Tca\Operations\PurgeOutcome;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\Repository\SubmissionState;
use GuzzleHttp\Psr7\Response;
use unit\library\Episciences\Tca\StorageAndMaintenanceTest;

final class CheckPurgerTest extends OperationsTestCase
{
    private string $journalFiles = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->journalFiles = sys_get_temp_dir() . '/tca_purge_' . bin2hex(random_bytes(6));
        mkdir($this->journalFiles);
    }

    protected function tearDown(): void
    {
        StorageAndMaintenanceTest::removeDirectory($this->journalFiles);
    }

    public function testErasesTheSubmissionAtTurnitinThenEverythingLocal(): void
    {
        $checkId = $this->completeCheckWithReports();
        $this->events()->record('PDF_STATUS', self::SUBMISSION_ID, '{"a":1}');
        $this->events()->record('PDF_STATUS', 'another-submission', '{"b":1}');
        $this->turnitinAnswers(new Response(204));

        self::assertSame(PurgeOutcome::PURGED, $this->purger()->purge($this->checks()->get($checkId), 'gdpr'));

        self::assertSame(['DELETE /api/v1/submissions/' . self::SUBMISSION_ID], $this->calls());
        self::assertSame('hard=true', $this->sent[0]->getUri()->getQuery());
        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::PURGED, $check->state);
        self::assertSame([null, null, null, null], [$check->ownerUid, $check->submitterUid, $check->overallMatchPercentage, $check->pdfPath]);
        self::assertSame(self::SUBMISSION_ID, $check->submissionId, 'audit trail');
        self::assertSame([], glob($this->journalFiles . '/5678/tca/*'), 'the reports of every PDF id');
        self::assertSame(['another-submission'], $this->db()->fetchCol('SELECT submission_id FROM tca_webhook_events'));
        self::assertTrue($this->logs()->hasInfoThatContains('Turnitin check purged'));
    }

    public function testWhenTurnitinCannotDeleteNothingLocalIsTouched(): void
    {
        $checkId = $this->completeCheckWithReports();
        $this->events()->record('PDF_STATUS', self::SUBMISSION_ID, '{"a":1}');
        $this->turnitinAnswers(new Response(500));

        self::assertSame(PurgeOutcome::FAILED, $this->purger()->purge($this->checks()->get($checkId), 'retention'));

        self::assertSame(SubmissionState::COMPLETE, $this->stateOf($checkId));
        self::assertCount(2, glob($this->journalFiles . '/5678/tca/*') ?: []);
        self::assertSame('1', (string)$this->db()->fetchOne('SELECT COUNT(*) FROM tca_webhook_events'));
        self::assertTrue($this->logs()->hasErrorThatContains('run the purge again'));
    }

    public function testASubmissionTurnitinRefusesToDeleteIsPurgedLocallyAndPointsToTheConsole(): void
    {
        $checkId = $this->completeCheckWithReports();
        $this->events()->record('PDF_STATUS', self::SUBMISSION_ID, '{"a":1}');
        $this->turnitinAnswers(new Response(409));

        self::assertSame(PurgeOutcome::PURGED_CHECK_TURNITIN_CONSOLE, $this->purger()->purge($this->checks()->get($checkId), 'gdpr'));

        self::assertSame(['DELETE /api/v1/submissions/' . self::SUBMISSION_ID], $this->calls(), 'not asked again');
        self::assertSame(SubmissionState::PURGED, $this->stateOf($checkId));
        self::assertSame([], glob($this->journalFiles . '/5678/tca/*'));
        self::assertSame('0', (string)$this->db()->fetchOne('SELECT COUNT(*) FROM tca_webhook_events'));
        self::assertTrue($this->logs()->hasCriticalThatContains('delete the submission in the Turnitin console'));
    }

    public function testASubmissionAlreadyGoneAtTurnitinIsPurgedLocally(): void
    {
        $checkId = $this->completeCheckWithReports();
        $this->turnitinAnswers(new Response(404));

        self::assertSame(PurgeOutcome::PURGED, $this->purger()->purge($this->checks()->get($checkId), 'gdpr'));
        self::assertSame(SubmissionState::PURGED, $this->stateOf($checkId));
    }

    public function testACheckWithoutTurnitinSubmissionIsPurgedWithoutCallingTurnitin(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);

        self::assertSame(PurgeOutcome::PURGED, $this->purger()->purge($this->checks()->get($checkId), 'gdpr'));

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::PURGED, $this->stateOf($checkId));
    }

    public function testASubmissionCreatedSinceTheCheckWasListedIsDeletedToo(): void
    {
        // Listed while QUEUED (e.g. before the confirmation prompt); the worker then creates and uploads the submission
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $listed = $this->checks()->get($checkId);
        self::advance($this->checks(), $checkId, SubmissionState::UPLOADED, self::SUBMISSION_ID, 'pdf-1');
        $this->turnitinAnswers(new Response(204));

        self::assertSame(PurgeOutcome::PURGED, $this->purger()->purge($listed, 'gdpr'));

        self::assertSame(['DELETE /api/v1/submissions/' . self::SUBMISSION_ID], $this->calls());
        self::assertSame(SubmissionState::PURGED, $this->stateOf($checkId));
    }

    public function testACheckAlreadyPurgedIsNotPurgedTwice(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $listed = $this->checks()->get($checkId);
        $this->checks()->markPurged($checkId);

        self::assertSame(PurgeOutcome::PURGED, $this->purger()->purge($listed, 'retention'));
        self::assertSame([], $this->calls());
    }

    public function testACheckInterruptedDuringItsCreationPointsToTheTurnitinConsole(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATING);
        $this->checks()->markFailed($checkId, new OutcomeUnknownException('interrupted', 'POST /submissions'));

        self::assertSame(PurgeOutcome::PURGED_CHECK_TURNITIN_CONSOLE, $this->purger()->purge($this->checks()->get($checkId), 'gdpr'));

        self::assertSame(SubmissionState::PURGED, $this->stateOf($checkId));
        self::assertTrue($this->logs()->hasCriticalThatContains('Turnitin console'));
    }

    public function testReportFilesThatCannotBeDeletedAreReportedAndARunAgainFinishesTheErasure(): void
    {
        $checkId = $this->completeCheckWithReports();
        $directory = $this->journalFiles . '/5678/tca';
        chmod($directory, 0555); // the files of a read-only directory cannot be deleted
        $this->turnitinAnswers(new Response(204));

        try {
            $outcome = $this->purger()->purge($this->checks()->get($checkId), 'gdpr');
        } finally {
            chmod($directory, 0775);
        }

        self::assertSame(PurgeOutcome::PURGED_FILES_LEFT, $outcome, 'never reported as complete while a report is on the disk');
        self::assertSame(SubmissionState::PURGED, $this->stateOf($checkId), 'erased at Turnitin: the worker must stop');
        self::assertCount(2, glob($directory . '/*') ?: []);
        self::assertTrue($this->logs()->hasCriticalThatContains('report files could not be deleted'));
        self::assertFalse($this->logs()->hasInfoThatContains('Turnitin check purged'));

        // Permissions fixed, the purge of the paper run again: the purged check is finished, Turnitin is not called again
        self::assertSame(PurgeOutcome::PURGED, $this->purger()->purge($this->checks()->get($checkId), 'gdpr'));
        self::assertSame([], glob($directory . '/*'));
        self::assertSame(['DELETE /api/v1/submissions/' . self::SUBMISSION_ID], $this->calls());
    }

    /** A COMPLETE check whose report was regenerated: the files of two PDF ids. */
    private function completeCheckWithReports(): int
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $check = $this->checks()->get($checkId);
        file_put_contents($this->storage()->reportPath($check, 'pdf-0')['absolute'], '%PDF-1.7 previous report');
        $path = $this->storage()->reportPath($check, 'pdf-1');
        file_put_contents($path['absolute'], '%PDF-1.7 report');
        $this->checks()->markComplete($checkId, 'pdf-1', $path['relative']);

        return $checkId;
    }

    private function purger(): CheckPurger
    {
        return new CheckPurger($this->context()->client, $this->checks(), $this->events(), $this->storage(), $this->logger());
    }

    private function storage(): JournalFilesReportStorage
    {
        return new JournalFilesReportStorage(fn(int $rvId): string => $this->journalFiles);
    }
}
