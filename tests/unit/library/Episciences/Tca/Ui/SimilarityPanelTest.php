<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Ui;

use Episciences\Tca\Dto\SubmissionErrorCode;
use Episciences\Tca\Repository\SubmissionRecord;
use DateTimeImmutable;
use Episciences\Tca\Ui\PanelAction;
use Episciences\Tca\Ui\PanelContext;
use Episciences\Tca\Ui\PanelStatus;
use Episciences\Tca\Ui\SimilarityPanel;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Tca\Ui\SimilarityPanel
 * @covers \Episciences\Tca\Dto\SubmissionErrorCode
 */
final class SimilarityPanelTest extends TestCase
{
    public function testAVersionNeverCheckedOffersTheCheckOnlyWhenTheJournalSwitchedItOn(): void
    {
        $enabled = SimilarityPanel::of(null, self::context());
        $disabled = SimilarityPanel::of(null, self::context(journalEnabled: false));
        $purged = SimilarityPanel::of(self::check('PURGED'), self::context());

        self::assertSame(PanelStatus::NOT_CHECKED, $enabled->status);
        self::assertSame([PanelAction::START], $enabled->actions);
        self::assertSame([], $disabled->actions);
        self::assertSame(PanelStatus::PURGED, $purged->status);
        self::assertSame([], $purged->actions, 'erased (retention, GDPR): never sent again from the page');
    }

    public function testARunningCheckWaitsAndOffersTheRefreshOnlyWhenTurnitinWorks(): void
    {
        $queued = SimilarityPanel::of(self::check('QUEUED'), self::context());
        $uploaded = SimilarityPanel::of(self::check('UPLOADED'), self::context());

        self::assertSame(PanelStatus::RUNNING, $queued->status);
        self::assertTrue($queued->isWaiting());
        self::assertSame('Analyse en cours…', $queued->message);
        self::assertSame([], $queued->actions, 'nothing to ask Turnitin before the upload');
        self::assertSame([PanelAction::REFRESH], $uploaded->actions);
    }

    public function testTheInteractiveReportIsOfferedAsSoonAsTheScoresAreStored(): void
    {
        $panel = SimilarityPanel::of(self::check('PDF_REQUESTED', ['overall_match_percentage' => 12]), self::context());

        self::assertTrue($panel->isWaiting());
        self::assertSame(12.0, $panel->score);
        self::assertSame([PanelAction::VIEW_REPORT, PanelAction::REFRESH], $panel->actions);
    }

    public function testACompleteCheckOffersTheReportAndThePdfWhenItIsArchived(): void
    {
        $withPdf = SimilarityPanel::of(self::check('COMPLETE', ['overall_match_percentage' => 42]), self::context(pdfStored: true));
        $withoutPdf = SimilarityPanel::of(self::check('COMPLETE', ['overall_match_percentage' => 42]), self::context());

        self::assertFalse($withPdf->isWaiting());
        self::assertSame([PanelAction::VIEW_REPORT, PanelAction::DOWNLOAD_PDF], $withPdf->actions);
        self::assertNull($withPdf->message);
        self::assertSame([PanelAction::VIEW_REPORT], $withoutPdf->actions);
        self::assertSame("Le rapport PDF n'est pas disponible.", $withoutPdf->message);
    }

    /**
     * @dataProvider bandProvider
     */
    public function testTheBadgeColourFollowsTheShownScore(float $score, string $band): void
    {
        self::assertSame($band, (new SimilarityPanel(PanelStatus::COMPLETE, score: $score))->band());
    }

    /** @return array<string, array{float, string}> */
    public static function bandProvider(): array
    {
        return [
            'zero' => [0.0, 'low'],
            'shown as 14' => [14.4, 'low'],
            'shown as 15' => [14.6, 'medium'],
            '30 is still orange' => [30.0, 'medium'],
            'shown as 30' => [30.4, 'medium'],
            'shown as 31' => [30.6, 'high'],
            'hundred' => [100.0, 'high'],
        ];
    }

    public function testAnErrorShowsItsTranslatedMessageAndOffersANewCheckOnlyWhenItMayEndOtherwise(): void
    {
        $refused = SimilarityPanel::of(self::check('ERROR', ['error_code' => 'TOO_LITTLE_TEXT']), self::context());
        $turnitinFailure = SimilarityPanel::of(self::check('ERROR', ['error_code' => 'Internal Server Error']), self::context());
        $noManuscript = SimilarityPanel::of(self::check('ERROR', ['error_code' => SubmissionErrorCode::MANUSCRIPT_UNAVAILABLE]), self::context());
        $disabledJournal = SimilarityPanel::of(self::check('ERROR', ['error_code' => 'PROCESSING_ERROR']), self::context(journalEnabled: false));

        self::assertSame(PanelStatus::ERROR, $refused->status);
        self::assertSame('Le document contient moins de 20 mots exploitables.', $refused->message);
        self::assertSame([], $refused->actions, 'the same file would be refused again, and billed');
        self::assertSame('Échec du traitement du fichier par Turnitin.', $turnitinFailure->message, 'unknown code: PROCESSING_ERROR');
        self::assertSame([PanelAction::START], $turnitinFailure->actions, 'a new check, billed: confirmed as a start');
        self::assertSame([PanelAction::START], $noManuscript->actions);
        self::assertSame([], $disabledJournal->actions);
    }

    public function testEveryErrorCodeOfTheSpecHasItsOwnMessage(): void
    {
        $codes = [...array_map(static fn(SubmissionErrorCode $code): string => $code->value, SubmissionErrorCode::cases()), SubmissionErrorCode::MANUSCRIPT_UNAVAILABLE, SubmissionErrorCode::MANUSCRIPT_TOO_LARGE];
        $messages = array_map(SimilarityPanel::errorMessage(...), $codes);

        self::assertCount(10, array_unique($messages));
        self::assertStringContainsString('rien n\'a été facturé', SimilarityPanel::errorMessage(SubmissionErrorCode::JOURNAL_DISABLED));
    }

    public function testABlockedCheckCanBeResumedUnlessSupportMustCheckItFirst(): void
    {
        $blocked = SimilarityPanel::of(self::check('FAILED', ['failed_step' => 'UPLOADED']), self::context());
        $manual = SimilarityPanel::of(self::check('FAILED', ['failed_step' => 'CREATING']), self::context());

        self::assertSame(PanelStatus::BLOCKED, $blocked->status);
        self::assertSame([PanelAction::RETRY], $blocked->actions);
        self::assertSame([], $manual->actions);
        self::assertStringContainsString('support technique', (string)$manual->message);
    }

    public function testACheckBlockedAfterItsScoresKeepsItsScoreAndReport(): void
    {
        $panel = SimilarityPanel::of(self::check('STALLED', ['failed_step' => 'PDF_REQUESTED', 'overall_match_percentage' => 18]), self::context());

        self::assertSame(18.0, $panel->score);
        self::assertSame([PanelAction::VIEW_REPORT, PanelAction::RETRY], $panel->actions);
    }

    public function testACheckTheWorkerNeverTookUpCanBeResumedAndIsNotPolledForever(): void
    {
        $now = new DateTimeImmutable('2026-12-18 23:00:00');
        $recent = SimilarityPanel::of(self::check('QUEUED', ['status_changed_at' => '2026-12-18 12:00:00']), self::context(now: $now));
        $stale = SimilarityPanel::of(self::check('QUEUED', ['status_changed_at' => '2026-12-18 10:00:00']), self::context(now: $now));

        self::assertTrue($recent->isWaiting());
        self::assertSame([], $recent->actions);
        self::assertSame(PanelStatus::BLOCKED, $stale->status);
        self::assertFalse($stale->isWaiting());
        self::assertSame([PanelAction::RETRY], $stale->actions);
    }

    public function testADeletedPaperOnlyKeepsItsReports(): void
    {
        $readOnly = self::context(pdfStored: true, canChange: false);

        self::assertSame([], SimilarityPanel::of(null, $readOnly)->actions);
        self::assertSame([], SimilarityPanel::of(self::check('UPLOADED'), $readOnly)->actions);
        self::assertSame([], SimilarityPanel::of(self::check('FAILED', ['failed_step' => 'UPLOADED']), $readOnly)->actions);
        self::assertSame([PanelAction::VIEW_REPORT, PanelAction::DOWNLOAD_PDF], SimilarityPanel::of(self::check('COMPLETE', ['overall_match_percentage' => 5]), $readOnly)->actions);
    }

    public function testAnEarlierVersionIsNeverCheckedAgain(): void
    {
        $earlier = self::context(latestVersion: false);

        self::assertSame([], SimilarityPanel::of(null, $earlier)->actions);
        self::assertSame([], SimilarityPanel::of(self::check('ERROR', ['error_code' => 'PROCESSING_ERROR']), $earlier)->actions);
        self::assertSame([PanelAction::REFRESH], SimilarityPanel::of(self::check('UPLOADED'), $earlier)->actions, 'a running check still follows its course');
    }

    public function testTheFileRefusalsAreThoseANewCheckWouldMeetAgain(): void
    {
        self::assertTrue(SubmissionErrorCode::refusesTheFile('CORRUPT_FILE'));
        self::assertTrue(SubmissionErrorCode::refusesTheFile(SubmissionErrorCode::MANUSCRIPT_TOO_LARGE));
        self::assertFalse(SubmissionErrorCode::refusesTheFile('PROCESSING_ERROR'));
        self::assertFalse(SubmissionErrorCode::refusesTheFile('Internal Server Error'));
        self::assertFalse(SubmissionErrorCode::refusesTheFile(SubmissionErrorCode::MANUSCRIPT_UNAVAILABLE));
    }

    private static function context(
        bool $journalEnabled = true,
        bool $pdfStored = false,
        bool $canChange = true,
        bool $latestVersion = true,
        ?DateTimeImmutable $now = null
    ): PanelContext {
        return new PanelContext($journalEnabled, $pdfStored, $canChange, $latestVersion, $now ?? new DateTimeImmutable('2026-12-18 10:00:00'));
    }

    /** @param array<string, mixed> $row */
    private static function check(string $status, array $row = []): SubmissionRecord
    {
        return SubmissionRecord::fromRow($row + [
            'id' => 1,
            'docid' => 5678,
            'paperid' => 1234,
            'rvid' => 3,
            'submission_id' => 'e884f478-9757-41c7-80da-37b94ebb2838',
            'status' => $status,
            'status_changed_at' => '2026-12-18 10:00:00',
            'created_at' => '2026-12-18 10:00:00',
        ]);
    }
}
