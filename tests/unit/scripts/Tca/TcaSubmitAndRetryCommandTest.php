<?php

declare(strict_types=1);

namespace unit\scripts\Tca;

use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Exception\OutcomeUnknownException;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Repository\SubmissionState;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use TcaRetryCommand;
use TcaSubmitCommand;

final class TcaSubmitAndRetryCommandTest extends TcaCommandTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->journalSetting(3, JournalSettings::ENABLED, '1');
    }

    public function testSubmitQueuesACheckWithTheAuthorAsOwnerAndTheEditorAsSubmitter(): void
    {
        $tester = $this->execute($this->submitCommand(), ['docid' => '5678', '--uid' => '9', '--force' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $check = $this->checks()->latestForDocId(5678);
        self::assertNotNull($check);
        self::assertSame([SubmissionState::QUEUED, 1234, 3, 77, 9], [$check->state, $check->paperId, $check->rvId, $check->ownerUid, $check->submitterUid]);
        self::assertEquals([new CheckSimilarityMessage($check->id, 5678)], $this->bus()->dispatched);
        self::assertSame([], $this->calls(), 'the worker calls Turnitin, not the command');
    }

    public function testSubmitAsksForConfirmationOfTheBillableSubmission(): void
    {
        $refused = $this->execute($this->submitCommand(), ['docid' => '5678', '--uid' => '9'], ['no']);
        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertNull($this->checks()->latestForDocId(5678));
        self::assertStringContainsString('billed', self::printed($refused));

        $confirmed = $this->execute($this->submitCommand(), ['docid' => '5678', '--uid' => '9'], ['yes']);
        self::assertSame(Command::SUCCESS, $confirmed->getStatusCode());
    }

    public function testSubmitWithoutConfirmationNorForceSubmitsNothing(): void
    {
        $tester = $this->execute($this->submitCommand(), ['docid' => '5678', '--uid' => '9']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $this->bus()->dispatched);
    }

    public function testSubmitRefusesASecondOpenCheckAnUnknownPaperAndTheMaintenanceMode(): void
    {
        $this->checkInState(SubmissionState::UPLOADED);
        $open = $this->execute($this->submitCommand(), ['docid' => '5678', '--uid' => '9', '--force' => true]);
        self::assertSame(Command::FAILURE, $open->getStatusCode());
        self::assertStringContainsString('already running or blocked', self::printed($open));

        $unknown = $this->execute($this->submitCommand(), ['docid' => '404', '--uid' => '9', '--force' => true]);
        self::assertStringContainsString('No paper version with DOCID 404', self::printed($unknown));

        $this->maintenance()->turnOn();
        $maintenance = $this->execute($this->submitCommand(), ['docid' => '1', '--uid' => '9', '--force' => true]);
        self::assertStringContainsString('maintenance mode is on', self::printed($maintenance));

        self::assertSame([], $this->bus()->dispatched);
    }

    public function testSubmitRefusesAJournalThatHasNotSwitchedTheCheckOn(): void
    {
        $this->db()->update('REVIEW_SETTING', ['VALUE' => '0'], ['RVID = ?' => 3]);
        $switchedOff = $this->execute($this->submitCommand(), ['docid' => '5678', '--uid' => '9', '--force' => true]);

        $this->db()->delete('REVIEW_SETTING', ['RVID = ?' => 3]);
        $neverSaved = $this->execute($this->submitCommand(), ['docid' => '5678', '--uid' => '9', '--force' => true]);

        foreach ([$switchedOff, $neverSaved] as $tester) {
            self::assertSame(Command::FAILURE, $tester->getStatusCode());
            self::assertStringContainsString('has not switched the Turnitin similarity check on', self::printed($tester));
        }
        self::assertNull($this->checks()->latestForDocId(5678));
        self::assertSame([], $this->bus()->dispatched);
    }

    public function testSubmitRequiresStrictIds(): void
    {
        foreach ([['docid' => '5678'], ['docid' => '12O', '--uid' => '9'], ['docid' => '5678', '--uid' => '9,10'], ['docid' => '-1', '--uid' => '9']] as $input) {
            self::assertSame(Command::INVALID, $this->execute($this->submitCommand(), $input + ['--force' => true])->getStatusCode(), (string)json_encode($input));
        }

        self::assertSame([], $this->bus()->dispatched);
    }

    public function testRetryResumesTheLatestCheckOfTheVersion(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $this->checks()->markFailed($checkId, new RuntimeException('down'));
        $this->turnitinAnswers(self::submissionJson('COMPLETE'));

        $tester = $this->execute(new TcaRetryCommand($this->services()), ['docid' => '5678']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Turnitin was asked at once', self::printed($tester));
        self::assertEquals([new SubmissionCompletedMessage(self::SUBMISSION_ID, 'COMPLETE')], $this->bus()->dispatched);
    }

    public function testRetryExplainsTheManualCheckThenAcceptsForce(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATING);
        $this->checks()->markFailed($checkId, new OutcomeUnknownException('interrupted', 'POST /submissions'));

        $refused = $this->execute(new TcaRetryCommand($this->services()), ['docid' => '5678']);
        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertStringContainsString('Check the Turnitin console', self::printed($refused));

        $forced = $this->execute(new TcaRetryCommand($this->services()), ['docid' => '5678', '--force' => true]);
        self::assertSame(Command::SUCCESS, $forced->getStatusCode());
        self::assertSame(SubmissionState::QUEUED, $this->stateOf($checkId));
    }

    public function testRetryAllFailedSkipsTheChecksNeedingAManualCheck(): void
    {
        $failed = $this->checkOfDocId(1, SubmissionState::CREATED);
        $this->checks()->markFailed($failed, new RuntimeException('down'));
        $manual = $this->checkOfDocId(2, SubmissionState::CREATING);
        $this->checks()->markFailed($manual, new OutcomeUnknownException('interrupted', 'POST /submissions'));

        $dryRun = $this->execute(new TcaRetryCommand($this->services()), ['--all-failed' => true, '--dry-run' => true]);
        self::assertStringContainsString('2 check(s) would be resumed', self::printed($dryRun));
        self::assertSame([SubmissionState::FAILED, SubmissionState::FAILED], [$this->stateOf($failed), $this->stateOf($manual)]);

        $tester = $this->execute(new TcaRetryCommand($this->services()), ['--all-failed' => true]);

        self::assertStringContainsString('1 resumed, 1 needing a manual check', self::printed($tester));
        self::assertSame([SubmissionState::CREATED, SubmissionState::FAILED], [$this->stateOf($failed), $this->stateOf($manual)]);
        self::assertEquals([new CheckSimilarityMessage($failed, 1)], $this->bus()->dispatched);
    }

    public function testRetryRefusesAmbiguousOptions(): void
    {
        foreach ([[], ['docid' => '1', '--all-failed' => true], ['--all-failed' => true, '--force' => true], ['docid' => '1x'], ['--all-failed' => true, '--limit' => '0'], ['docid' => '1', '--dry-run' => true], ['docid' => '1', '--force' => true, '--dry-run' => true]] as $input) {
            self::assertSame(Command::INVALID, $this->execute(new TcaRetryCommand($this->services()), $input)->getStatusCode());
        }
    }

    private function submitCommand(): TcaSubmitCommand
    {
        return new TcaSubmitCommand(
            $this->services(),
            static fn(int $docId): ?array => $docId === 404 ? null : ['paperId' => 1234, 'rvId' => 3, 'authorUid' => 77]
        );
    }
}
