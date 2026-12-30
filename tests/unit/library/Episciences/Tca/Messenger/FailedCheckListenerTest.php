<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Messenger;

use Episciences\Tca\Exception\TransientApiException;
use Episciences\Tca\Messenger\FailedCheckListener;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Repository\SubmissionState;
use Monolog\Logger;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * @covers \Episciences\Tca\Messenger\FailedCheckListener
 */
final class FailedCheckListenerTest extends HandlerTestCase
{
    public function testBlocksTheCheckWhenTheRetriesAreOver(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $envelope = new Envelope(new CheckSimilarityMessage($checkId, 5678));
        $cause = new TransientApiException('x', 'PUT /submissions/{id}/original', 503);

        $this->listener()(new WorkerMessageFailedEvent($envelope, 'tca', new HandlerFailedException($envelope, [$cause])));

        $check = $this->checks()->get($checkId);
        self::assertSame(SubmissionState::FAILED, $check->state);
        self::assertSame(SubmissionState::CREATED, $check->failedStep);
        self::assertSame('PUT /submissions/{id}/original: HTTP 503', $check->lastError);
    }

    public function testFindsTheCheckOfAWebhookMessageAndMarksItsEvent(): void
    {
        $checkId = $this->checkInState(SubmissionState::PDF_REQUESTED);
        $eventId = $this->events()->record('PDF_STATUS', self::SUBMISSION_ID, '{"a":1}')->id;
        $envelope = new Envelope(new PdfStatusMessage(self::SUBMISSION_ID, 'pdf-1', 'SUCCESS', $eventId));

        $this->listener()(new WorkerMessageFailedEvent($envelope, 'tca', new RuntimeException('disk full')));

        self::assertSame(SubmissionState::FAILED, $this->stateOf($checkId));
        self::assertSame('RuntimeException', $this->checks()->get($checkId)->lastError);
        self::assertSame('FAILED', $this->eventStatus($eventId));
    }

    public function testLeavesAMessageThatWillBeRetried(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $envelope = new Envelope(new CheckSimilarityMessage($checkId, 5678));
        $event = new WorkerMessageFailedEvent($envelope, 'tca', new RuntimeException('x'));
        $event->setForRetry();

        $this->listener()($event);

        self::assertSame(SubmissionState::CREATED, $this->stateOf($checkId));
    }

    public function testTakesTheFirstOfSeveralWrappedExceptions(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $envelope = new Envelope(new CheckSimilarityMessage($checkId, 5678));
        $wrapped = new HandlerFailedException($envelope, [new TransientApiException('x', 'GET /webhooks', 502), new RuntimeException('y')]);

        $this->listener()(new WorkerMessageFailedEvent($envelope, 'tca', $wrapped));

        self::assertSame('GET /webhooks: HTTP 502', $this->checks()->get($checkId)->lastError);
    }

    public function testAMessageOfAnUnknownCheckIsOnlyLogged(): void
    {
        $envelope = new Envelope(new CheckSimilarityMessage(404, 5678));

        $this->listener()(new WorkerMessageFailedEvent($envelope, 'tca', new RuntimeException('x')));

        self::assertTrue($this->logs()->hasWarningThatContains('gave up'));
    }

    public function testNeverStopsTheWorkerWhenTheDatabaseIsDown(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $this->db()->query('DROP TABLE tca_submissions');
        $envelope = new Envelope(new CheckSimilarityMessage($checkId, 5678));

        $this->listener()(new WorkerMessageFailedEvent($envelope, 'tca', new RuntimeException('database gone')));

        self::assertTrue($this->logs()->hasErrorThatContains('could not be marked FAILED'));
    }

    public function testIgnoresTheMessagesOfOtherQueues(): void
    {
        $envelope = new Envelope(new \stdClass());

        $this->listener()(new WorkerMessageFailedEvent($envelope, 'solr_index', new RuntimeException('x')));

        self::assertFalse($this->logs()->hasWarningRecords());
    }

    private function listener(): FailedCheckListener
    {
        return new FailedCheckListener($this->checks(), $this->events(), new Logger('tca', [$this->logs()]));
    }
}
