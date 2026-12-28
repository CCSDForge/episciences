<?php

declare(strict_types=1);

namespace unit\scripts\Tca;

use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Repository\SubmissionState;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\Console\Command\Command;
use TcaCheckPendingCommand;
use unit\library\Episciences\Tca\Repository\TcaTestDatabase;
use Zend_Db_Adapter_Pdo_Sqlite;
use TcaMaintenanceCommand;
use TcaStatusCommand;

/**
 * tca:status, tca:check-pending, tca:maintenance.
 */
final class TcaMonitoringCommandsTest extends TcaCommandTestCase
{
    public function testStatusShowsEveryCheckOfTheVersionLatestFirst(): void
    {
        $first = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->checks()->markComplete($first, 'pdf-1', '5678/tca/report.pdf');
        $second = $this->checks()->create(5678, 1234, 3, 42, 7);
        self::assertNotNull($second);

        $tester = $this->execute(new TcaStatusCommand($this->services()), ['id' => '5678']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = self::printed($tester);
        self::assertLessThan(strpos($display, sprintf('Check #%d', $first)), strpos($display, sprintf('Check #%d', $second->id)));
        self::assertStringContainsString('5678/tca/report.pdf', $display);
    }

    public function testStatusFindsACheckByItsTurnitinSubmission(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);

        $tester = $this->execute(new TcaStatusCommand($this->services()), ['id' => self::SUBMISSION_ID]);

        self::assertStringContainsString(sprintf('Check #%d, DOCID 5678: UPLOADED', $checkId), self::printed($tester));
        self::assertSame(Command::FAILURE, $this->execute(new TcaStatusCommand($this->services()), ['id' => '999'])->getStatusCode());
    }

    /**
     * @dataProvider errorAdviceProvider
     */
    public function testStatusTellsWhatToDoAboutACheckInError(string $errorCode, string $advice, bool $suggestsANewCheck): void
    {
        $this->journalSetting(3, JournalSettings::ENABLED, '1');
        $this->checks()->markError($this->checkInState(SubmissionState::UPLOADED), $errorCode);

        $display = self::printed($this->execute(new TcaStatusCommand($this->services()), ['id' => '5678']));

        self::assertStringContainsString($advice, $display);
        self::assertSame($suggestsANewCheck, str_contains($display, 'tca:submit 5678'));
    }

    /** @return array<string, array{string, string, bool}> */
    public static function errorAdviceProvider(): array
    {
        return [
            'failure of Turnitin' => ['PROCESSING_ERROR', 'Turnitin failed to process the file', true],
            'undocumented code' => ['Internal Server Error', 'Turnitin failed to process the file', true],
            'file refused' => ['TOO_LITTLE_TEXT', 'would end the same way', false],
            'file too large' => ['MANUSCRIPT_TOO_LARGE', 'would end the same way', false],
            'no manuscript' => ['MANUSCRIPT_UNAVAILABLE', 'No manuscript could be obtained', true],
        ];
    }

    public function testStatusSuggestsNoNewCheckForAJournalThatSwitchedTheCheckOff(): void
    {
        $this->checks()->markError($this->checkInState(SubmissionState::UPLOADED), 'PROCESSING_ERROR');

        $display = self::printed($this->execute(new TcaStatusCommand($this->services()), ['id' => '5678']));

        self::assertStringContainsString('switched the similarity check off', $display);
        self::assertStringNotContainsString('tca:submit', $display);
    }

    public function testStatusSuggestsNoNewCheckForAnErrorAlreadyReplaced(): void
    {
        $this->checks()->markError($this->checkInState(SubmissionState::UPLOADED), 'PROCESSING_ERROR');
        self::assertNotNull($this->checks()->create(5678, 1234, 3, 42, 7));

        foreach (['5678', self::SUBMISSION_ID] as $id) {
            $display = self::printed($this->execute(new TcaStatusCommand($this->services()), ['id' => $id]));

            self::assertStringContainsString('PROCESSING_ERROR', $display);
            self::assertStringNotContainsString('tca:submit', $display);
        }
    }

    public function testStatusRefreshHandlesTheAnswerOfTurnitinAtOnce(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $report = '{"submission_id":"' . self::SUBMISSION_ID . '","status":"COMPLETE","overall_match_percentage":42,"time_generated":"2023-01-01T10:00:00Z"}';
        // GET similarity (poll), GET similarity (handler), POST similarity/pdf
        $this->turnitinAnswers(new Response(200, [], $report), new Response(200, [], $report), new Response(200, [], '{"id":"pdf-7"}'));

        $tester = $this->execute(new TcaStatusCommand($this->services()), ['id' => '5678', '--refresh' => true]);

        self::assertStringContainsString('Turnitin: COMPLETE (progress)', self::printed($tester));
        $check = $this->checks()->get($checkId);
        self::assertSame([SubmissionState::PDF_REQUESTED, 42.0, 'pdf-7'], [$check->state, $check->overallMatchPercentage, $check->pdfId]);
        self::assertSame([], $this->bus()->dispatched, 'handled in the command, not queued');
    }

    public function testStatusRefreshAsksNothingInMaintenanceMode(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->maintenance()->turnOn();

        $tester = $this->execute(new TcaStatusCommand($this->services()), ['id' => '5678', '--refresh' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('--refresh is ignored', self::printed($tester));
        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->checks()->get($checkId)->state);
    }

    public function testCheckPendingHandsTheFinishedStepsToTheQueue(): void
    {
        $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->turnitinAnswers(self::similarityJson('COMPLETE'));

        $tester = $this->execute(new TcaCheckPendingCommand($this->services()));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Polled: 1, finished at Turnitin: 1', self::printed($tester));
        self::assertEquals([new SimilarityCompletedMessage(self::SUBMISSION_ID)], $this->bus()->dispatched);
    }

    public function testCheckPendingStopsWhileAnotherRunIsInProgress(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $db = $this->db();
        self::assertInstanceOf(Zend_Db_Adapter_Pdo_Sqlite::class, $db);
        TcaTestDatabase::holdLockElsewhere($db, $this->services()->runLock()->scoped(TcaCheckPendingCommand::LOCK));

        $tester = $this->execute(new TcaCheckPendingCommand($this->services()));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Another tca:check-pending run is in progress: nothing polled', self::printed($tester));
        self::assertSame([], $this->calls(), 'Turnitin not asked');
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->stateOf($checkId));
    }

    public function testCheckPendingReleasesItsLockAfterARun(): void
    {
        $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->turnitinAnswers(self::similarityJson('PROCESSING'), self::similarityJson('PROCESSING'));
        $command = new TcaCheckPendingCommand($this->services());

        $this->execute($command);

        self::assertTrue($this->services()->runLock()->acquire(TcaCheckPendingCommand::LOCK), 'released by the run');
    }

    public function testCheckPendingPausesInMaintenanceMode(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->maintenance()->turnOn();

        $tester = $this->execute(new TcaCheckPendingCommand($this->services()));

        self::assertStringContainsString('nothing polled', self::printed($tester));
        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->stateOf($checkId), 'not stalled while Turnitin is unavailable');
    }

    public function testMaintenanceTurnsTheSwitchOnAndOff(): void
    {
        $on = $this->execute(new TcaMaintenanceCommand($this->services()), ['--on' => true]);
        self::assertTrue($this->maintenance()->isOn());
        self::assertStringContainsString('maintenance mode ON', self::printed($on));
        self::assertTrue($this->logs()->hasNoticeThatContains('turned on'));

        self::assertStringContainsString('maintenance mode ON', self::printed($this->execute(new TcaMaintenanceCommand($this->services()))), 'status');

        $this->execute(new TcaMaintenanceCommand($this->services()), ['--off' => true]);
        self::assertFalse($this->maintenance()->isOn());

        self::assertSame(Command::INVALID, $this->execute(new TcaMaintenanceCommand($this->services()), ['--on' => true, '--off' => true])->getStatusCode());
    }
}
