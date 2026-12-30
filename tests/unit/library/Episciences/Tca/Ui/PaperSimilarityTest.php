<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Ui;

use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\TcaServices;
use Episciences\Tca\Ui\ActionOutcome;
use Episciences\Tca\Ui\PanelAction;
use Episciences\Tca\Ui\PanelContext;
use Episciences\Tca\Ui\PaperSimilarity;
use Episciences\Tca\Ui\PanelStatus;
use GuzzleHttp\Psr7\Response;
use Monolog\LogRecord;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Tca\Operations\OperationsTestCase;

/**
 * @covers \Episciences\Tca\Ui\PaperSimilarity
 * @covers \Episciences\Tca\Ui\ActionOutcome
 */
final class PaperSimilarityTest extends OperationsTestCase
{
    private const string VIEWER_URL = 'https://crossref.turnitin.example/viewer/launch?token=secret-bearer-token';

    private ?string $journalFiles = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journalFiles = sys_get_temp_dir() . '/tca_ui_' . bin2hex(random_bytes(6));
        $this->journalSetting(3, JournalSettings::ENABLED, '1');
    }

    protected function tearDown(): void
    {
        if ($this->journalFiles !== null && is_dir($this->journalFiles)) {
            exec('rm -rf ' . escapeshellarg($this->journalFiles));
        }
        parent::tearDown();
    }

    public function testStartQueuesABillableCheckWithTheEditorAsSubmitter(): void
    {
        $outcome = $this->similarity()->start(5678, 9, $this->panelContext());

        self::assertTrue($outcome->done);
        $check = $this->checks()->latestForDocId(5678);
        self::assertNotNull($check);
        self::assertSame(9, $check->submitterUid);
        self::assertEquals([new CheckSimilarityMessage($check->id, 5678)], $this->bus()->dispatched);
        self::assertSame([], $this->calls(), 'the worker calls Turnitin, not the page');
    }

    public function testStartExplainsEachRefusal(): void
    {
        $this->checkInState(SubmissionState::UPLOADED);
        self::assertSame('Cette version a déjà été analysée.', $this->similarity()->start(5678, 9, $this->panelContext())->message, 'not offered while a check runs');

        self::assertSame("Le contrôle de similarité n'est pas activé pour cette revue.", $this->similarity()->start(1, 9, $this->panelContext(false))->message);
        self::assertSame("Une analyse ne peut être lancée que sur la dernière version de l'article.", $this->similarity()->start(1, 9, new PanelContext(true, latestVersion: false))->message);
        self::assertSame('Cet article ne peut plus être modifié.', $this->similarity()->start(1, 9, new PanelContext(true, canChange: false))->message);

        // The journal switched the check off since the page was shown: refused by the check starter
        $this->db()->update('REVIEW_SETTING', ['VALUE' => '0'], ['RVID = ?' => 3]);
        self::assertSame("Le contrôle de similarité n'est pas activé pour cette revue.", $this->similarity()->start(1, 9, $this->panelContext())->message);

        $this->maintenance()->turnOn();
        self::assertSame(PaperSimilarity::MAINTENANCE, $this->similarity()->start(1, 9, $this->panelContext())->message);
        self::assertSame([], $this->bus()->dispatched);
    }

    public function testRefreshHandsTheFinishedStepToTheWorker(): void
    {
        $this->checkInState(SubmissionState::UPLOADED);
        $this->turnitinAnswers(self::submissionJson('COMPLETE', ['capabilities' => ['SIMILARITY']]));

        $outcome = $this->similarity()->refresh(5678, $this->panelContext());

        self::assertTrue($outcome->done);
        self::assertStringContainsString('Turnitin a terminé cette étape', $outcome->message);
        self::assertCount(1, $this->bus()->dispatched);
        self::assertInstanceOf(SubmissionCompletedMessage::class, $this->bus()->dispatched[0]);
    }

    public function testRefreshSaysWhetherTurnitinIsStillWorkingOrUnreachable(): void
    {
        $this->checkInState(SubmissionState::UPLOADED);
        $this->turnitinAnswers(self::submissionJson('PROCESSING'), new Response(503));

        self::assertSame('Turnitin traite encore le document.', $this->similarity()->refresh(5678, $this->panelContext())->message);
        self::assertSame(PaperSimilarity::TURNITIN_UNREACHABLE, $this->similarity()->refresh(5678, $this->panelContext())->message);
        self::assertSame([], $this->bus()->dispatched);
    }

    public function testRefreshAsksNothingWhenNoStepWaitsForTurnitinOrInMaintenance(): void
    {
        self::assertFalse($this->similarity()->refresh(5678, $this->panelContext())->done);

        $this->checkInState(SubmissionState::UPLOADED);
        $this->maintenance()->turnOn();

        self::assertSame(PaperSimilarity::MAINTENANCE, $this->similarity()->refresh(5678, $this->panelContext())->message);
        self::assertSame([], $this->calls());
    }

    public function testRetryResumesAnInterruptedCheckWithoutANewSubmission(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $this->checks()->markFailed($checkId, new RuntimeException('down'));

        $outcome = $this->similarity()->retry(5678, $this->panelContext());

        self::assertTrue($outcome->done);
        self::assertSame(SubmissionState::CREATED, $this->stateOf($checkId));
        self::assertEquals([new CheckSimilarityMessage($checkId, 5678)], $this->bus()->dispatched);
    }

    public function testAfterAFailureOfTurnitinANewCheckIsAStartNeverARetry(): void
    {
        $failed = $this->checkInState(SubmissionState::CREATED);
        $this->checks()->markError($failed, 'PROCESSING_ERROR');

        self::assertFalse($this->similarity()->retry(5678, $this->panelContext())->done, 'billable: only through the confirmed start');
        $outcome = $this->similarity()->start(5678, 9, $this->panelContext());

        self::assertTrue($outcome->done);
        $latest = $this->checks()->latestForDocId(5678);
        self::assertNotNull($latest);
        self::assertNotSame($failed, $latest->id);
        self::assertSame(SubmissionState::QUEUED, $latest->state);
    }

    public function testRetryLeavesACheckNeedingAManualCheckToSupport(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATING);
        $this->checks()->markFailed($checkId, new \Episciences\Tca\Exception\OutcomeUnknownException('interrupted', 'POST /submissions'));

        $outcome = $this->similarity()->retry(5678, $this->panelContext());

        self::assertFalse($outcome->done);
        self::assertStringContainsString('support technique', $outcome->message);
        self::assertSame([], $this->bus()->dispatched);
        self::assertFalse($this->similarity()->retry(1, $this->panelContext())->done, 'no check: nothing to retry');
    }

    public function testTheViewerUrlIsGivenOnceAndNeverLogged(): void
    {
        $this->completeCheck();
        $this->turnitinAnswers(new Response(200, ['Content-Type' => 'application/json'], (string)json_encode(['viewer_url' => self::VIEWER_URL])));

        $url = $this->similarity()->viewerUrl(5678, 9, 'fr', $this->panelContext());

        self::assertSame(self::VIEWER_URL, $url);
        $body = json_decode($this->sentBodies[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['9', 'fr'], [$body['viewer_user_id'], $body['locale']]);
        self::assertFalse($body['viewer_permissions']['may_view_match_submission_info']);
        foreach ($this->logs()->getRecords() as $record) {
            self::assertStringNotContainsString('secret-bearer-token', json_encode($record->toArray(), JSON_THROW_ON_ERROR));
        }
    }

    public function testTheViewerIsRefusedWithoutAReportOrWhenTurnitinFails(): void
    {
        self::assertInstanceOf(ActionOutcome::class, $this->similarity()->viewerUrl(5678, 9, 'en', $this->panelContext()));

        $this->completeCheck();
        $this->turnitinAnswers(new Response(500));
        $failed = $this->similarity()->viewerUrl(5678, 9, 'en', $this->panelContext());

        self::assertInstanceOf(ActionOutcome::class, $failed);
        self::assertSame(PaperSimilarity::TURNITIN_UNREACHABLE, $failed->message);
        self::assertTrue($this->logs()->hasWarningThatContains('Turnitin viewer URL not available'));
    }

    public function testThePdfIsTheArchivedReportOfTheLatestCompleteCheck(): void
    {
        self::assertNull($this->similarity()->latestPdf(5678, $this->panelContext()));

        $path = $this->completeCheck();
        file_put_contents($path, '%PDF-1.7');

        self::assertSame($path, $this->similarity()->latestPdf(5678, $this->panelContext()));
        $panel = $this->similarity()->panel(5678, $this->panelContext());
        self::assertSame(PanelStatus::COMPLETE, $panel->status);
        self::assertTrue($panel->offers(PanelAction::DOWNLOAD_PDF));
    }

    public function testThePagePanelOfAJournalThatHasNotSwitchedTheCheckOnOnlyShowsTheChecksMade(): void
    {
        self::assertNull($this->similarity()->pagePanel(5678, $this->panelContext(false)));
        self::assertSame([PanelAction::START], $this->similarity()->pagePanel(5678, $this->panelContext())?->actions);

        $this->completeCheck();

        $panel = $this->similarity()->pagePanel(5678, $this->panelContext(false));
        self::assertSame(PanelStatus::COMPLETE, $panel?->status, 'the reports already made stay available');
    }

    public function testAForgedRequestCannotBillACheckThePanelDoesNotOffer(): void
    {
        $this->completeCheck();
        $refused = $this->checkInState(SubmissionState::CREATED, 6000, 'refused-file', 6000);
        $this->checks()->markError($refused, 'UNSUPPORTED_FILETYPE');

        self::assertSame('Cette version a déjà été analysée.', $this->similarity()->start(5678, 9, $this->panelContext())->message);
        self::assertFalse($this->similarity()->start(6000, 9, $this->panelContext())->done, 'the same file would be refused again');
        self::assertFalse($this->similarity()->retry(6000, $this->panelContext())->done);
        self::assertSame([], $this->bus()->dispatched);
    }

    public function testRefreshSaysWhenTurnitinRefusesTheCheckForGood(): void
    {
        $this->checkInState(SubmissionState::UPLOADED);
        $this->turnitinAnswers(new Response(404));

        self::assertSame(PaperSimilarity::TURNITIN_REFUSED, $this->similarity()->refresh(5678, $this->panelContext())->message);
    }

    public function testRetryQueuesACheckTheWorkerNeverTookUp(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $later = new PanelContext(true, now: new \DateTimeImmutable('2026-11-25 10:00:00', new \DateTimeZone('UTC')));

        $outcome = $this->similarity()->retry(5678, $later);

        self::assertTrue($outcome->done);
        self::assertEquals([new CheckSimilarityMessage($checkId, 5678)], $this->bus()->dispatched);
        self::assertFalse($this->similarity()->retry(5678, $this->panelContext())->done, 'not offered while the worker may still take it up');
    }

    private function panelContext(bool $journalEnabled = true): PanelContext
    {
        return new PanelContext($journalEnabled, now: $this->now());
    }

    /** A COMPLETE check of DOCID 5678 with a score of 12 %; returns the absolute path of its report. */
    private function completeCheck(): string
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $paths = $this->storage()->reportPath($this->checks()->get($checkId), 'pdf-1');
        self::assertTrue($this->checks()->markComplete($checkId, 'pdf-1', $paths['relative']));
        $this->db()->update('tca_submissions', ['overall_match_percentage' => 12], ['id = ?' => $checkId]);

        return $paths['absolute'];
    }

    private function storage(): JournalFilesReportStorage
    {
        return new JournalFilesReportStorage(fn(int $rvId): ?string => $this->journalFiles);
    }

    private function similarity(): PaperSimilarity
    {
        return new PaperSimilarity(new TcaServices(
            self::tcaConfig(),
            $this->logger(),
            $this->recorder(),
            new RetryPolicy(maxAttempts: 1),
            new ArrayAdapter(0, false),
            $this->db(),
            self::queueOver($this->bus()),
            $this->maintenance(),
            $this->storage()
        ), static fn(int $docId): array => ['paperId' => 1000 + $docId, 'rvId' => 3, 'authorUid' => 77]);
    }
}
