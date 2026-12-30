<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Messenger;

use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Messenger\Message\TcaMessage;
use Episciences\Tca\Messenger\TcaTransport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use unit\library\Episciences\Messenger\Enqueue\FlakyMessageBus;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Tca\TcaTestTrait;

/**
 * @covers \Episciences\Tca\Enqueue\TcaQueue
 * @covers \Episciences\Tca\Messenger\TcaTransport
 * @covers \Episciences\Tca\Messenger\Message\CheckSimilarityMessage
 * @covers \Episciences\Tca\Messenger\Message\SubmissionCompletedMessage
 * @covers \Episciences\Tca\Messenger\Message\SimilarityCompletedMessage
 * @covers \Episciences\Tca\Messenger\Message\PdfStatusMessage
 */
final class TcaQueueAndTransportTest extends TestCase
{
    use TcaTestTrait;
    public function testDispatchesTheMessage(): void
    {
        $bus = new SpyMessageBus();
        $message = new SimilarityCompletedMessage('s1', 12);

        self::queueOver($bus)->dispatch($message);

        self::assertSame([$message], $bus->dispatched);
    }

    public function testDefersWithADelay(): void
    {
        $bus = new SpyMessageBus();

        self::queueOver($bus)->defer(new CheckSimilarityMessage(1, 5678), 600);

        $envelope = $bus->dispatched[0];
        self::assertInstanceOf(Envelope::class, $envelope);
        self::assertSame(600_000, $envelope->last(DelayStamp::class)?->getDelay());
    }

    /**
     * @dataProvider messageProvider
     */
    public function testAMessageThatCouldNotBeQueuedCanBeRebuiltFromTheFailureStore(TcaMessage $message, string $action): void
    {
        $store = new SpyEnqueueFailureStore();

        $bus = new FlakyMessageBus(10);
        self::queueOver($bus, $store)->dispatch($message);

        self::assertSame($action, $store->recorded[0]['action']);
        self::assertEquals($message, TcaQueue::rebuild(['action' => $action] + $store->recorded[0]['payload']));
    }

    /** @return array<string, array{TcaMessage, string}> */
    public static function messageProvider(): array
    {
        return [
            'check' => [new CheckSimilarityMessage(4, 5678), 'check'],
            'submission complete' => [new SubmissionCompletedMessage('s1', 'COMPLETE', null, ['SIMILARITY', 'VIEWER'], 7), 'submission'],
            'submission error' => [new SubmissionCompletedMessage('s1', 'ERROR', 'CORRUPT_FILE'), 'submission'],
            'similarity' => [new SimilarityCompletedMessage('s1'), 'similarity'],
            'pdf' => [new PdfStatusMessage('s1', 'pdf-1', 'SUCCESS', 9), 'pdf'],
            'pdf without its id' => [new PdfStatusMessage('s1', null, 'SUCCESS', 9), 'pdf'],
        ];
    }

    public function testADeferralThatCannotBeQueuedFailsTheHandler(): void
    {
        $bus = new FlakyMessageBus(1);
        $store = new SpyEnqueueFailureStore();

        try {
            self::queueOver($bus, $store)->defer(new CheckSimilarityMessage(1, 5678), 600);
            self::fail('The failure must reach the handler, so that its message is not acknowledged.');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $store->recorded);
    }

    public function testTheWebhookSendIsImmediateAndReportsAFailure(): void
    {
        $spy = new SpyMessageBus();
        self::queueOver($spy)->send(new SimilarityCompletedMessage('s1', 2));
        self::assertEquals([new SimilarityCompletedMessage('s1', 2)], $spy->dispatched);

        $bus = new FlakyMessageBus(1);
        $store = new SpyEnqueueFailureStore();

        try {
            self::queueOver($bus, $store)->send(new SimilarityCompletedMessage('s1', 2));
            self::fail('The failure must reach the webhook endpoint, so that it answers 500.');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $store->recorded, 'Turnitin sends the event again: no dispatch-failure row');
    }

    public function testRefusesAnUnknownFailureRow(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TcaQueue::rebuild(['action' => 'index']);
    }

    public function testTheMessagesKnowWhatTheyConcern(): void
    {
        self::assertSame([4, null, null], [(new CheckSimilarityMessage(4, 5))->checkId(), (new CheckSimilarityMessage(4, 5))->submissionId(), (new CheckSimilarityMessage(4, 5))->webhookEventId()]);
        self::assertSame([null, 's1', 3], [(new PdfStatusMessage('s1', 'p', 'SUCCESS', 3))->checkId(), (new PdfStatusMessage('s1', 'p', 'SUCCESS', 3))->submissionId(), (new PdfStatusMessage('s1', 'p', 'SUCCESS', 3))->webhookEventId()]);
        self::assertNull((new SimilarityCompletedMessage('s1'))->checkId());
        self::assertNull((new SubmissionCompletedMessage('s1', 'COMPLETE'))->checkId());
    }

    /**
     * @dataProvider invalidMessageProvider
     */
    public function testRejectsMessagesWithoutTheirIds(\Closure $build): void
    {
        $this->expectException(InvalidArgumentException::class);

        $build();
    }

    /** @return array<string, array{\Closure}> */
    public static function invalidMessageProvider(): array
    {
        return [
            'submission' => [static fn(): SubmissionCompletedMessage => new SubmissionCompletedMessage(' ', 'COMPLETE')],
            'similarity' => [static fn(): SimilarityCompletedMessage => new SimilarityCompletedMessage('')],
            'pdf' => [static fn(): PdfStatusMessage => new PdfStatusMessage('s1', '', 'SUCCESS')],
        ];
    }

    public function testRetriesCoverTheEightHourMaintenanceWindow(): void
    {
        $strategy = TcaTransport::retryStrategy();
        $message = new CheckSimilarityMessage(1, 2);
        $total = 0;
        $retries = 0;

        for ($retryCount = 0; ; $retryCount++) {
            $envelope = new Envelope($message, $retryCount > 0 ? [new RedeliveryStamp($retryCount)] : []);

            if (!$strategy->isRetryable($envelope)) {
                break;
            }

            $total += $strategy->getWaitingTime($envelope);
            $retries++;
        }

        self::assertSame(13, $retries);
        // 1+2+4+8+16+32 minutes, then 7 hours, with Messenger's ±10 % jitter
        self::assertGreaterThan(0.9 * 483 * 60_000, $total);
        self::assertLessThan(1.1 * 483 * 60_000, $total);
        self::assertGreaterThan(8 * 3600_000 * 0.9, $total);
    }

    public function testTheTransportOutlastsTheLongestHandling(): void
    {
        $config = TcaTransport::config();

        self::assertSame('tca', $config->name);
        // Fetch, then creation and upload with all their HTTP attempts and Retry-After waits (10 min each)
        $fetch = 900;
        $create = 5 * 60 + 4 * 600;
        $upload = 5 * 900 + 4 * 600;
        self::assertGreaterThan($fetch + $create + $upload, $config->redeliverTimeoutSeconds);
        self::assertCount(4, TcaTransport::messageClasses());
    }
}
