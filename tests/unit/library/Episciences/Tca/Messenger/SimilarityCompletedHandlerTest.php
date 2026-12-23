<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Messenger;

use Episciences\Tca\Exception\TransientApiException;
use Episciences\Tca\Messenger\Handler\SimilarityCompletedHandler;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Repository\SubmissionState;
use GuzzleHttp\Psr7\Response;

/**
 * @covers \Episciences\Tca\Messenger\Handler\SimilarityCompletedHandler
 * @covers \Episciences\Tca\Messenger\Handler\AbstractTcaHandler
 * @covers \Episciences\Tca\Messenger\Message\SimilarityCompletedMessage
 */
final class SimilarityCompletedHandlerTest extends HandlerTestCase
{
    public function testStoresTheScoresAndRequestsThePdf(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $eventId = $this->events()->record('SIMILARITY_COMPLETE', self::SUBMISSION_ID, '{"a":1}')->id;
        $this->turnitinAnswers($this->report('2017-11-06T19:14:45Z', 15), new Response(200, [], '{"id":"pdf-1"}'));

        $this->handle($eventId);

        self::assertSame([
            'GET /api/v1/submissions/' . self::SUBMISSION_ID . '/similarity',
            'POST /api/v1/submissions/' . self::SUBMISSION_ID . '/similarity/pdf',
        ], $this->calls());
        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::PDF_REQUESTED, $check->state);
        self::assertSame(15.0, $check->overallMatchPercentage);
        self::assertSame('pdf-1', $check->pdfId);
        self::assertSame('PROCESSED', $this->eventStatus($eventId));
    }

    public function testTheSameReportReceivedTwiceGetsOnePdf(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->turnitinAnswers(
            $this->report('2017-11-06T19:14:45Z', 15),
            new Response(200, [], '{"id":"pdf-1"}'),
            $this->report('2017-11-06T19:14:45Z', 15)
        );

        $this->handle();
        $this->handle();

        self::assertCount(3, $this->calls(), 'The second message reads the report but requests no PDF');
        self::assertSame('pdf-1', $this->checks()->get($checkId)->pdfId);
    }

    public function testAPdfRequestThatFailedIsMadeWhenTheMessageIsRetried(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->turnitinAnswers($this->report('2017-11-06T19:14:45Z', 15), new Response(503));

        try {
            $this->handle();
            self::fail('The 503 must reach Messenger.');
        } catch (TransientApiException) {
        }

        // Retried: the scores are already stored, the PDF is still requested
        $this->turnitinAnswers($this->report('2017-11-06T19:14:45Z', 15), new Response(200, [], '{"id":"pdf-1"}'));
        $this->handle();

        self::assertSame(SubmissionState::PDF_REQUESTED, $this->stateOf($checkId));
        self::assertSame('pdf-1', $this->checks()->get($checkId)->pdfId);
    }

    public function testARegeneratedReportGetsItsOwnPdf(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->checks()->markComplete($checkId, 'pdf-1', 'report.pdf');
        $this->turnitinAnswers($this->report('2017-11-07T08:00:00Z', 3), new Response(200, [], '{"id":"pdf-2"}'));

        $this->handle();

        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::PDF_REQUESTED, $check->state);
        self::assertSame(3.0, $check->overallMatchPercentage);
        self::assertSame('pdf-2', $check->pdfId);
    }

    public function testAPdfOfARegeneratedReportIsRequestedOnTheRetry(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->checks()->markComplete($checkId, 'pdf-1', 'report.pdf');
        $this->turnitinAnswers($this->report('2017-11-07T08:00:00Z', 3), new Response(503));

        try {
            $this->handle();
            self::fail('The 503 must reach Messenger.');
        } catch (TransientApiException) {
        }

        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->stateOf($checkId));
        $this->turnitinAnswers($this->report('2017-11-07T08:00:00Z', 3), new Response(200, [], '{"id":"pdf-2"}'));
        $this->handle();

        self::assertSame([SubmissionState::PDF_REQUESTED, 'pdf-2'], [$this->stateOf($checkId), $this->checks()->get($checkId)->pdfId]);
    }

    public function testAnOldReportOfACompleteCheckChangesNothing(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->checks()->saveReport($checkId, \Episciences\Tca\Dto\SimilarityReport::fromPayload(new \Episciences\Tca\Dto\Payload([
            'submission_id' => self::SUBMISSION_ID, 'status' => 'COMPLETE', 'time_generated' => '2017-11-07T08:00:00Z',
        ])));
        $this->checks()->markComplete($checkId, 'pdf-1', 'report.pdf');
        $this->turnitinAnswers($this->report('2017-11-06T19:14:45Z', 15));

        $this->handle();

        self::assertSame(SubmissionState::COMPLETE, $this->stateOf($checkId));
        self::assertCount(1, $this->calls());
    }

    public function testAReportNotCompleteYetIsRetriedByMessenger(): void
    {
        $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->turnitinAnswers(new Response(200, [], '{"submission_id":"' . self::SUBMISSION_ID . '","status":"PROCESSING"}'));

        $this->expectException(TransientApiException::class);

        $this->handle();
    }

    public function testACheckNotUploadedYetIsLeftAlone(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);

        $this->handle();

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::CREATED, $this->stateOf($checkId));
    }

    public function testDefersTheMessageInMaintenanceMode(): void
    {
        $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $this->maintenance()->turnOn();

        $this->handle();

        self::assertSame([], $this->calls());
        self::assertCount(1, $this->bus()->dispatched);
    }

    private function report(string $generated, int|float $overall): Response
    {
        return new Response(200, [], json_encode([
            'submission_id' => self::SUBMISSION_ID,
            'status' => 'COMPLETE',
            'overall_match_percentage' => $overall,
            'time_generated' => $generated,
        ], JSON_THROW_ON_ERROR));
    }

    private function handle(?int $eventId = null): void
    {
        (new SimilarityCompletedHandler($this->context()))(new SimilarityCompletedMessage(self::SUBMISSION_ID, $eventId));
    }
}
