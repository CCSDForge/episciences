<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Messenger;

use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Dto\SimilarityReport;
use Episciences\Tca\Exception\TransientApiException;
use Episciences\Tca\Messenger\Handler\PdfStatusHandler;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\Repository\SubmissionState;
use GuzzleHttp\Psr7\Response;
use unit\library\Episciences\Tca\StorageAndMaintenanceTest;

/**
 * @covers \Episciences\Tca\Messenger\Handler\PdfStatusHandler
 * @covers \Episciences\Tca\Messenger\Handler\AbstractTcaHandler
 * @covers \Episciences\Tca\Messenger\Message\PdfStatusMessage
 */
final class PdfStatusHandlerTest extends HandlerTestCase
{
    private string $journalFiles = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->journalFiles = sys_get_temp_dir() . '/tca_journal_' . bin2hex(random_bytes(6));
        mkdir($this->journalFiles);
    }

    protected function tearDown(): void
    {
        StorageAndMaintenanceTest::removeDirectory($this->journalFiles);
    }

    public function testArchivesTheReportPdf(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $eventId = $this->events()->record('PDF_STATUS', self::SUBMISSION_ID, '{"a":1}')->id;
        $this->turnitinAnswers(new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-1.7 report'));

        $this->handle('pdf-1', 'SUCCESS', $eventId);

        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::COMPLETE, $check->state);
        self::assertSame(sprintf('5678/tca/report-%d-pdf-1.pdf', $checkId), $check->pdfPath);
        self::assertSame('%PDF-1.7 report', file_get_contents($this->journalFiles . '/' . $check->pdfPath));
        self::assertSame([basename((string)$check->pdfPath)], $this->filesOf('5678/tca'), 'No temporary file left');
        self::assertSame('PROCESSED', $this->eventStatus($eventId));
    }

    public function testTheStatusOfThePdfOfAReportReplacedSinceIsNotArchived(): void
    {
        // A regenerated report put the check back in REPORT_REQUESTED and forgot pdf-1; its new PDF is not requested yet
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $eventId = $this->events()->record('PDF_STATUS', self::SUBMISSION_ID, '{"c":1}')->id;

        $this->handle('pdf-1', 'SUCCESS', $eventId);
        $this->handle('pdf-1', 'FAILED');

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->stateOf($checkId), 'neither archived for the new scores nor blocked');
        self::assertSame('PROCESSED', $this->eventStatus($eventId));
    }

    public function testAPdfArchivedBeforeAnInterruptionIsNotDownloadedAgain(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->writeReport($checkId, '%PDF-1.7 earlier');

        $this->handle('pdf-1', 'SUCCESS');

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::COMPLETE, $this->stateOf($checkId));
    }

    public function testAnIncompleteFileIsNeverTakenForTheReport(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->writeReport($checkId, '');
        $this->turnitinAnswers(new Response(200, [], '%PDF-1.7 complete'));

        $this->handle('pdf-1', 'SUCCESS');

        self::assertCount(1, $this->calls());
        self::assertSame('%PDF-1.7 complete', file_get_contents($this->journalFiles . '/' . $this->checks()->get($checkId)->pdfPath));
    }

    public function testAnAnswerThatIsNotAPdfBlocksTheCheckWithoutLeavingAFile(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->turnitinAnswers(new Response(200, ['Content-Type' => 'text/html'], '<html>maintenance</html>'));

        $this->handle('pdf-1', 'SUCCESS');

        self::assertSame(SubmissionState::FAILED, $this->stateOf($checkId));
        self::assertSame([], $this->filesOf('5678/tca'));
    }

    public function testAPdfNotReadyYetIsRetriedByMessenger(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->turnitinAnswers(new Response(202, [], '{"status":"PENDING"}'));

        try {
            $this->handle('pdf-1', 'SUCCESS');
            self::fail('The 202 must reach Messenger.');
        } catch (TransientApiException) {
        }

        self::assertSame(SubmissionState::PDF_REQUESTED, $this->stateOf($checkId));
        self::assertSame([], $this->filesOf('5678/tca'));
    }

    public function testAnUnusableStorageBlocksTheCheckWithoutRetrying(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $storage = new JournalFilesReportStorage(static fn(int $rvId): ?string => null);

        (new PdfStatusHandler($this->context(), $storage))(new PdfStatusMessage(self::SUBMISSION_ID, 'pdf-1', 'SUCCESS'));

        self::assertSame(SubmissionState::FAILED, $this->stateOf($checkId));
        self::assertSame('ReportStorageException', $this->checks()->get($checkId)->lastError);
    }

    public function testTheReportOfARegeneratedReportReplacesThePreviousOne(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->turnitinAnswers(new Response(200, [], '%PDF-1.7 first'), new Response(200, [], '%PDF-1.7 second'));
        $this->handle('pdf-1', 'SUCCESS');
        $first = (string)$this->checks()->get($checkId)->pdfPath;
        // Regenerated: newer scores, back to REPORT_REQUESTED, a new PDF requested
        $this->checks()->saveReport($checkId, SimilarityReport::fromPayload(new Payload([
            'submission_id' => self::SUBMISSION_ID, 'status' => 'COMPLETE', 'time_generated' => '2030-01-01T00:00:00Z',
        ])));
        $this->checks()->markPdfRequested($checkId, 'pdf-2');

        $this->handle('pdf-2', 'SUCCESS');

        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::COMPLETE, $check->state);
        self::assertNotSame($first, $check->pdfPath);
        self::assertSame([basename((string)$check->pdfPath)], $this->filesOf('5678/tca'), 'The previous report is deleted');
    }

    public function testAReportRecordedByAnotherWorkerIsKept(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        // The other worker records the same PDF while this one downloads it
        $this->turnitinAnswers(function () use ($checkId): Response {
            $this->checks()->markComplete($checkId, 'pdf-1', sprintf('5678/tca/report-%d-pdf-1.pdf', $checkId));

            return new Response(200, [], '%PDF-1.7 report');
        });

        $this->handle('pdf-1', 'SUCCESS');

        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::COMPLETE, $check->state);
        self::assertFileExists($this->journalFiles . '/' . $check->pdfPath, 'The recorded report must never be deleted');
    }

    public function testAFailedRenderingIsResumedWithANewPdfRequest(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);

        $this->handle('pdf-1', 'FAILED');

        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::FAILED, $check->state);
        self::assertSame(SubmissionState::REPORT_REQUESTED, $check->failedStep);
        self::assertNull($check->pdfId);
        self::assertTrue($this->logs()->hasWarningThatContains('rendering failed'));
    }

    public function testAPdfExpiredAtTurnitinIsRequestedAgain(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->turnitinAnswers(new Response(404));

        $this->handle('pdf-1', 'SUCCESS');

        $check = $this->checks()->get($checkId);
        self::assertSame([SubmissionState::FAILED, SubmissionState::REPORT_REQUESTED, null], [$check->state, $check->failedStep, $check->pdfId]);
        self::assertSame([], $this->filesOf('5678/tca'));
    }

    public function testAnEventAboutAnOlderPdfRequestIsIgnored(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);

        $this->handle('pdf-older', 'SUCCESS');

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::PDF_REQUESTED, $this->stateOf($checkId));
    }

    public function testAnEventWithoutPdfIdIsAboutThePdfRecordedForTheCheck(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->turnitinAnswers(new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-1.7 report'));

        $this->handle(null, 'SUCCESS');

        self::assertSame(['GET /api/v1/submissions/' . self::SUBMISSION_ID . '/similarity/pdf/pdf-1'], $this->calls());
        self::assertSame(sprintf('5678/tca/report-%d-pdf-1.pdf', $checkId), $this->checks()->get($checkId)->pdfPath);
    }

    public function testAFailedRenderingWithoutPdfIdBlocksTheCheck(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);

        $this->handle(null, 'FAILED');

        self::assertSame(SubmissionState::FAILED, $this->stateOf($checkId));
    }

    public function testAPendingRenderingChangesNothing(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);

        $this->handle('pdf-1', 'PENDING');

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::PDF_REQUESTED, $this->stateOf($checkId));
    }

    public function testACompleteCheckIsLeftAlone(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->checks()->markComplete($checkId, 'pdf-1', 'kept.pdf');

        $this->handle('pdf-1', 'SUCCESS');

        self::assertSame([], $this->calls());
        self::assertSame('kept.pdf', $this->checks()->get($checkId)->pdfPath);
    }

    public function testDefersTheMessageInMaintenanceMode(): void
    {
        $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->maintenance()->turnOn();

        $this->handle('pdf-1', 'SUCCESS');

        self::assertSame([], $this->calls());
        self::assertCount(1, $this->bus()->dispatched);
    }

    private function handle(?string $pdfId, string $status, ?int $eventId = null): void
    {
        $storage = new JournalFilesReportStorage(fn(int $rvId): string => $this->journalFiles);
        (new PdfStatusHandler($this->context(), $storage))(new PdfStatusMessage(self::SUBMISSION_ID, $pdfId, $status, $eventId));
    }

    private function writeReport(int $checkId, string $content): void
    {
        $path = sprintf('%s/5678/tca/report-%d-pdf-1.pdf', $this->journalFiles, $checkId);
        mkdir(dirname($path), 0775, true);
        file_put_contents($path, $content);
    }

    /** @return list<string> */
    private function filesOf(string $relativeDirectory): array
    {
        $files = glob($this->journalFiles . '/' . $relativeDirectory . '/*') ?: [];

        return array_map(basename(...), $files);
    }
}
