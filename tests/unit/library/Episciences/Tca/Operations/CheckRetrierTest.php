<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Operations;

use Episciences\Tca\Exception\OutcomeUnknownException;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Operations\CheckRetrier;
use Episciences\Tca\Operations\RetryOutcome;
use Episciences\Tca\Repository\SubmissionState;
use GuzzleHttp\Psr7\Response;
use RuntimeException;

final class CheckRetrierTest extends OperationsTestCase
{
    public function testAFailureBeforeTurnitinIsQueuedAgainForTheWorker(): void
    {
        $checkId = $this->blockedAt(SubmissionState::CREATED);

        self::assertSame(RetryOutcome::REQUEUED, $this->retry($checkId));

        self::assertSame(SubmissionState::CREATED, $this->stateOf($checkId), 'resumed where it stopped: the upload');
        self::assertEquals([new CheckSimilarityMessage($checkId, 5678)], $this->bus()->dispatched);
        self::assertSame([], $this->calls());
    }

    public function testAFailureWaitingForTurnitinAsksTurnitinAtOnce(): void
    {
        $checkId = $this->blockedAt(SubmissionState::UPLOADED);
        $this->turnitinAnswers(self::submissionJson('COMPLETE'));

        self::assertSame(RetryOutcome::POLLED, $this->retry($checkId));

        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId));
        self::assertEquals([new SubmissionCompletedMessage(self::SUBMISSION_ID, 'COMPLETE')], $this->bus()->dispatched);
    }

    public function testAStalledPdfIsCheckedAgain(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->checks()->markStalled($checkId);
        $this->turnitinAnswers(new Response(200, [], '{"status":"SUCCESS"}'));

        self::assertSame(RetryOutcome::POLLED, $this->retry($checkId));

        self::assertEquals([new PdfStatusMessage(self::SUBMISSION_ID, 'pdf-1', 'SUCCESS')], $this->bus()->dispatched);
    }

    public function testAStillRunningRenderingIsLeftToThePollingBackstop(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->checks()->markStalled($checkId);
        $this->turnitinAnswers(new Response(202));

        self::assertSame(RetryOutcome::POLLED, $this->retry($checkId));

        self::assertSame(SubmissionState::PDF_REQUESTED, $this->stateOf($checkId));
        self::assertSame([], $this->bus()->dispatched);
    }

    public function testACheckBlockedDuringItsCreationIsOnlyResumedWhenForced(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATING);
        $this->checks()->markFailed($checkId, new OutcomeUnknownException('interrupted', 'POST /submissions'));

        self::assertSame(RetryOutcome::NEEDS_MANUAL_CHECK, $this->retry($checkId));
        self::assertSame(SubmissionState::FAILED, $this->stateOf($checkId));
        self::assertSame([], $this->bus()->dispatched);

        self::assertSame(RetryOutcome::REQUEUED, $this->retry($checkId, true));
        self::assertSame(SubmissionState::QUEUED, $this->stateOf($checkId), 'a new submission is created');
        self::assertEquals([new CheckSimilarityMessage($checkId, 5678)], $this->bus()->dispatched);
        self::assertTrue($this->logs()->hasInfoThatContains('resumed by tca:retry'));
    }

    public function testACheckLeftInCreatingIsBlockedForAManualCheck(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATING);

        $this->later('PT11H');
        self::assertSame(RetryOutcome::NOTHING_TO_RETRY, $this->retry($checkId), 'the worker may still be creating it');
        self::assertSame(SubmissionState::CREATING, $this->stateOf($checkId));

        $this->later('PT2H');
        self::assertSame(RetryOutcome::NEEDS_MANUAL_CHECK, $this->retry($checkId));
        self::assertTrue($this->checks()->get($checkId)->needsManualCheck());

        self::assertSame(RetryOutcome::REQUEUED, $this->retry($checkId, true));
        self::assertSame(SubmissionState::QUEUED, $this->stateOf($checkId));
    }

    public function testACheckWaitingForTheWorkerIsQueuedAgainAndWaitedForFromNow(): void
    {
        $checkId = $this->checkInState(SubmissionState::QUEUED);
        $this->later('PT13H');

        self::assertSame(RetryOutcome::REQUEUED, $this->retry($checkId));

        self::assertEquals([new CheckSimilarityMessage($checkId, 5678)], $this->bus()->dispatched);
        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::QUEUED, $check->state);
        self::assertEquals($this->now(), $check->statusChangedAt, 'the panel shows it running again, not 13 hours late');
    }

    public function testARunningOrFinishedCheckHasNothingToRetry(): void
    {
        $running = $this->checkOfDocId(1, SubmissionState::REPORT_REQUESTED);
        $finished = $this->checkOfDocId(2, SubmissionState::PDF_REQUESTED);
        $this->checks()->markComplete($finished, 'pdf-1', 'report.pdf');

        self::assertSame(RetryOutcome::NOTHING_TO_RETRY, $this->retry($running));
        self::assertSame(RetryOutcome::NOTHING_TO_RETRY, $this->retry($finished, true));
        self::assertSame([], $this->bus()->dispatched);
        self::assertSame([], $this->calls());
    }

    private function blockedAt(SubmissionState $state): int
    {
        $checkId = $this->checkInState($state);
        $this->checks()->markFailed($checkId, new RuntimeException('down'));

        return $checkId;
    }

    private function retry(int $checkId, bool $force = false): RetryOutcome
    {
        $retrier = new CheckRetrier($this->checks(), $this->context()->queue, $this->poller(), $this->logger());

        return $retrier->retry($this->checks()->get($checkId), $force);
    }
}
