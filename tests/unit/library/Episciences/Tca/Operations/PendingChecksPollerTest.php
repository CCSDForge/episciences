<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Operations;

use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Messenger\Message\TcaMessage;
use Episciences\Tca\Operations\PollOutcome;
use Episciences\Tca\Operations\PollReport;
use Episciences\Tca\Repository\SubmissionState;
use GuzzleHttp\Psr7\Response;
use Monolog\LogRecord;

final class PendingChecksPollerTest extends OperationsTestCase
{
    /** @var list<TcaMessage> */
    private array $handedOver = [];

    public function testAFinishedSubmissionWhoseWebhookIsLostIsHandedOverAfter30Minutes(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $this->later('PT31M');
        $this->turnitinAnswers(self::submissionJson('COMPLETE', ['capabilities' => ['SIMILARITY']]));

        $report = $this->runBackstop();

        self::assertSame([1, 1, 0], [$report->polled, $report->progressed, $report->errors]);
        self::assertEquals([new SubmissionCompletedMessage(self::SUBMISSION_ID, 'COMPLETE', null, ['SIMILARITY'])], $this->handedOver);
        self::assertSame(['GET /api/v1/submissions/' . self::SUBMISSION_ID], $this->calls());
        self::assertEquals($this->now(), $this->checks()->get($checkId)->lastPolledAt);
    }

    public function testACheckIsNotPolledBefore30MinutesNorTwiceWithin30Minutes(): void
    {
        $this->checkInState(SubmissionState::UPLOADED);
        $this->later('PT29M');
        self::assertSame(0, $this->runBackstop()->polled, 'too early');

        $this->later('PT2M');
        $this->turnitinAnswers(self::submissionJson('PROCESSING'));
        self::assertSame(1, $this->runBackstop()->polled);
        self::assertSame([], $this->handedOver);

        $this->later('PT20M');
        self::assertSame(0, $this->runBackstop()->polled, 'polled 20 minutes ago');

        $this->later('PT11M');
        $this->turnitinAnswers(self::submissionJson('PROCESSING'));
        self::assertSame(1, $this->runBackstop()->polled, 'every 30 minutes');
    }

    public function testAFinishedReportIsHandedOver(): void
    {
        $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->later('PT1H');
        $this->turnitinAnswers(self::similarityJson('COMPLETE'));

        $this->runBackstop();

        self::assertEquals([new SimilarityCompletedMessage(self::SUBMISSION_ID)], $this->handedOver);
        self::assertSame(['GET /api/v1/submissions/' . self::SUBMISSION_ID . '/similarity'], $this->calls());
    }

    public function testARenderedPdfIsHandedOverWithTheRecordedPdfId(): void
    {
        $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->later('PT1H');
        $this->turnitinAnswers(new Response(200, [], '{"status":"SUCCESS"}'), new Response(202), new Response(409));

        $this->runBackstop();
        $this->later('PT31M');
        $this->runBackstop();
        $this->later('PT31M');
        $this->runBackstop();

        self::assertEquals([new PdfStatusMessage(self::SUBMISSION_ID, 'pdf-1', 'SUCCESS'), new PdfStatusMessage(self::SUBMISSION_ID, 'pdf-1', 'FAILED')], $this->handedOver, 'pending (202) is not handed over');
        self::assertSame('GET /api/v1/submissions/' . self::SUBMISSION_ID . '/similarity/pdf/pdf-1/status', $this->calls()[0]);
    }

    public function testAPdfExpiredAtTurnitinIsHandedOverAsFailed(): void
    {
        $this->checkInState(SubmissionState::PDF_REQUESTED);
        $this->later('PT1H');
        $this->turnitinAnswers(new Response(404));

        $this->runBackstop();

        self::assertEquals([new PdfStatusMessage(self::SUBMISSION_ID, 'pdf-1', 'FAILED')], $this->handedOver);
    }

    public function testNoProgressAtTurnitinWithin48HoursStallsTheCheck(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->later('PT48H');
        $this->turnitinAnswers(self::similarityJson('PROCESSING'));

        $report = $this->runBackstop();

        self::assertSame([$checkId], $report->stalled);
        self::assertSame(SubmissionState::STALLED, $this->stateOf($checkId));
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->checks()->get($checkId)->failedStep, 'tca:retry resumes it there');
        self::assertTrue($this->logs()->hasWarningThatContains('stalled'));
    }

    public function testAStepFinishedLateIsHandedOverNotStalled(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $this->later('PT50H');
        $this->turnitinAnswers(self::submissionJson('ERROR', ['error_code' => 'CORRUPT_FILE']));

        $report = $this->runBackstop();

        self::assertSame([], $report->stalled);
        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId), 'the worker handles the message');
        self::assertEquals([new SubmissionCompletedMessage(self::SUBMISSION_ID, 'ERROR', 'CORRUPT_FILE')], $this->handedOver);
    }

    public function testATurnitinFailureIsAskedAgainAtTheNextPollAndStallsAfter48Hours(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $this->later('PT1H');
        $this->turnitinAnswers(new Response(500));

        $report = $this->runBackstop();

        self::assertSame([1, 0, 1], [$report->polled, $report->progressed, $report->errors]);
        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId));
        self::assertTrue($this->logs()->hasWarningThatContains('could not be polled'));

        $this->later('PT48H');
        $this->turnitinAnswers(new Response(404));
        self::assertSame([$checkId], $this->runBackstop()->stalled);
    }

    public function testATransientFailureNeverStallsACheck(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $this->later('PT49H');
        $this->turnitinAnswers(new Response(503));

        $report = $this->runBackstop();

        self::assertSame([[], 1], [$report->stalled, $report->errors]);
        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId), 'asked again at the next run');
    }

    public function testAWebhookWaitingInTheQueueIsNotCountedAsMissing(): void
    {
        for ($docId = 1; $docId <= 11; $docId++) {
            $this->checkOfDocId($docId, SubmissionState::UPLOADED);
            $this->turnitinAnswers(self::submissionJson('COMPLETE'));
        }

        // The webhooks of all but one arrived, and wait for a worker with a backlog
        $this->later('PT5M');
        for ($docId = 1; $docId <= 10; $docId++) {
            $this->events()->record('SUBMISSION_COMPLETE', 'submission-' . $docId, '{"id":"submission-' . $docId . '"}');
        }

        $this->later('PT1H');
        $report = $this->runBackstop();

        self::assertSame([11, 1], [$report->progressed, $report->missingWebhooks]);
        self::assertFalse($this->logs()->hasCriticalRecords());
    }

    /** A single step finished without its webhook is enough, when no webhook at all arrived for 24 hours. */
    public function testAStepWithoutItsWebhookAndNoWebhookFor24HoursRaisesACriticalAlert(): void
    {
        $this->events()->record('SUBMISSION_COMPLETE', 'submission-99', '{"id":"submission-99"}');
        $this->later('PT24H');
        $this->checkOfDocId(1, SubmissionState::UPLOADED);
        $this->turnitinAnswers(self::submissionJson('COMPLETE'));

        $this->later('PT1H');
        $report = $this->runBackstop();

        self::assertSame([1, 1], [$report->progressed, $report->missingWebhooks]);
        self::assertTrue($this->logs()->hasCriticalThatContains('webhooks are not received'));
    }

    public function testAMissingWebhookWhileOthersStillArriveIsNotAnAlert(): void
    {
        $this->checkOfDocId(1, SubmissionState::UPLOADED);
        $this->turnitinAnswers(self::submissionJson('COMPLETE'));
        $this->later('PT1H');
        $this->events()->record('SUBMISSION_COMPLETE', 'submission-99', '{"id":"submission-99"}');
        $this->later('PT23H');

        $report = $this->runBackstop();

        self::assertSame(1, $report->missingWebhooks);
        self::assertFalse($this->logs()->hasCriticalRecords(), 'a webhook arrived 23 hours ago');
    }

    public function testNoWebhookFor24HoursWithoutAMissingOneIsNotAnAlert(): void
    {
        $this->checkOfDocId(1, SubmissionState::UPLOADED);
        $this->turnitinAnswers(self::submissionJson('PROCESSING'));
        $this->later('PT25H');

        $this->runBackstop();

        self::assertFalse($this->logs()->hasCriticalRecords(), 'nothing finished: no webhook was due');
    }

    public function testChecksWaitingForTheWorkerAreReportedButLeftAsTheyAre(): void
    {
        $queued = $this->checkOfDocId(1, SubmissionState::QUEUED);
        $created = $this->checkOfDocId(2, SubmissionState::CREATED);
        $this->later('PT11H');
        self::assertSame([], $this->runBackstop()->stuckBeforeTurnitin);

        $this->later('PT2H');
        $report = $this->runBackstop();

        self::assertSame([$queued, $created], $report->stuckBeforeTurnitin);
        self::assertSame([SubmissionState::QUEUED, SubmissionState::CREATED], [$this->stateOf($queued), $this->stateOf($created)]);
        self::assertSame([], $this->calls());
        $warnings = array_filter($this->logs()->getRecords(), static fn(LogRecord $r): bool => str_contains($r->message, 'is the tca worker running'));
        self::assertCount(1, $warnings, 'one entry per run, not per check');
        self::assertSame([$queued, $created], array_values($warnings)[0]->context['check_ids']);
    }

    public function testPollingOneCheckNotWaitingForTurnitinAsksNothing(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);

        $result = $this->poller()->pollOne($this->checks()->get($checkId), $this->sink(...));

        self::assertSame(PollOutcome::WAITING, $result->outcome);
        self::assertSame([], $this->calls());
    }

    private function runBackstop(): PollReport
    {
        return $this->poller()->run($this->sink(...), 50);
    }

    private function sink(TcaMessage $message): void
    {
        $this->handedOver[] = $message;
    }
}
