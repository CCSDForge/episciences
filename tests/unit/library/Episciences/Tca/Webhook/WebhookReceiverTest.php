<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Webhook;

use DateTimeImmutable;
use DateTimeZone;
use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Repository\RecordedWebhookEvent;
use Episciences\Tca\Repository\WebhookEventRepository;
use Episciences\Tca\Webhook\WebhookReceiver;
use Episciences\Tca\Webhook\WebhookResponse;
use Episciences\Tca\Webhook\WebhookSignature;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use unit\library\Episciences\Messenger\Enqueue\FlakyMessageBus;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Tca\Repository\TcaTestDatabase;
use unit\library\Episciences\Tca\TcaTestTrait;
use Zend_Db_Adapter_Pdo_Sqlite;
use Zend_Db_Exception;

final class WebhookReceiverTest extends TestCase
{
    use TcaTestTrait;
    private const string KEY = 'Turnitin2018';
    private const string SUBMISSION_ID = 'e884f478-9757-41c7-80da-37b94ebb2838';

    private ?Zend_Db_Adapter_Pdo_Sqlite $db = null;
    private ?WebhookEventRepository $events = null;
    private ?SpyMessageBus $bus = null;
    private ?TestHandler $logs = null;

    protected function setUp(): void
    {
        $now = new DateTimeImmutable('2026-11-24 10:00:00', new DateTimeZone('UTC'));
        $this->db = TcaTestDatabase::create();
        $this->events = new WebhookEventRepository($this->db, static fn(): DateTimeImmutable => $now);
        $this->bus = new SpyMessageBus();
        $this->logs = new TestHandler();
    }

    public function testSubmissionCompleteIsStoredQueuedAndAcknowledgedWith201(): void
    {
        $body = (string)json_encode([
            'id' => self::SUBMISSION_ID,
            'owner' => '42',
            'status' => 'COMPLETE',
            'capabilities' => ['INDEX', 'VIEWER', 'SIMILARITY'],
            'page_count' => 15,
        ]);

        $response = $this->receive('SUBMISSION_COMPLETE', $body);

        self::assertSame([201, 'OK'], [$response->status, $response->body]);
        self::assertSame([['SUBMISSION_COMPLETE', self::SUBMISSION_ID, 'QUEUED', $body]], $this->storedEvents());
        self::assertEquals(
            [new SubmissionCompletedMessage(self::SUBMISSION_ID, 'COMPLETE', null, ['INDEX', 'VIEWER', 'SIMILARITY'], 1)],
            $this->bus()->dispatched
        );
        self::assertTrue($this->logs()->hasInfoThatContains('Turnitin webhook received'));
        self::assertSame(['id' => self::SUBMISSION_ID, 'owner' => '42', 'status' => 'COMPLETE', 'capabilities' => ['INDEX', 'VIEWER', 'SIMILARITY'], 'page_count' => 15], $this->logs()->getRecords()[0]->context['payload'], 'spec §4.10: full payload logged');
    }

    public function testSubmissionCompleteInErrorCarriesTheErrorCode(): void
    {
        $this->receive('SUBMISSION_COMPLETE', (string)json_encode(['id' => self::SUBMISSION_ID, 'status' => 'ERROR', 'error_code' => 'CANNOT_EXTRACT_TEXT']));

        self::assertEquals([new SubmissionCompletedMessage(self::SUBMISSION_ID, 'ERROR', 'CANNOT_EXTRACT_TEXT', [], 1)], $this->bus()->dispatched);
    }

    public function testSimilarityCompleteNamesTheSubmissionInSubmissionId(): void
    {
        $body = (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'overall_match_percentage' => 94, 'status' => 'COMPLETE']);

        self::assertSame(201, $this->receive('SIMILARITY_COMPLETE', $body)->status);
        self::assertEquals([new SimilarityCompletedMessage(self::SUBMISSION_ID, 1)], $this->bus()->dispatched);
        self::assertSame(self::SUBMISSION_ID, $this->storedEvents()[0][1]);
    }

    public function testPdfStatusCarriesThePdfIdWhenThePayloadNamesIt(): void
    {
        $this->receive('PDF_STATUS', (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'pdf_id' => 'pdf-9', 'status' => 'SUCCESS']));

        self::assertEquals([new PdfStatusMessage(self::SUBMISSION_ID, 'pdf-9', 'SUCCESS', 1)], $this->bus()->dispatched);
    }

    public function testPdfStatusWithoutPdfIdLeavesItToTheRecordedPdf(): void
    {
        // An "id" field is not taken for the PDF id: its meaning is not documented
        $this->receive('PDF_STATUS', (string)json_encode(['id' => 'something', 'submission_id' => self::SUBMISSION_ID, 'status' => 'SUCCESS']));

        self::assertEquals([new PdfStatusMessage(self::SUBMISSION_ID, null, 'SUCCESS', 1)], $this->bus()->dispatched);
    }

    public function testAWrongSignatureIsRefusedWith403AndNothingIsStored(): void
    {
        $body = (string)json_encode(['submission_id' => self::SUBMISSION_ID]);

        foreach ([null, '', hash_hmac('sha256', $body, 'another secret'), WebhookSignature::sign(self::KEY, $body . ' ')] as $signature) {
            $response = $this->receiver()->receive('SIMILARITY_COMPLETE', $signature, $body);
            self::assertSame([403, 'Invalid signature'], [$response->status, $response->body]);
        }

        self::assertSame([], $this->storedEvents());
        self::assertSame([], $this->bus()->dispatched);
        self::assertTrue($this->logs()->hasWarningThatContains('missing or invalid signature'));
        self::assertFalse($this->logs()->hasInfoThatContains('Turnitin webhook received'), 'an unsigned payload is not logged');
    }

    public function testWithoutSigningSecretTheEventIsLeftToTurnitinWith500(): void
    {
        $receiver = $this->receiver(new WebhookSignature(''));
        $body = (string)json_encode(['submission_id' => self::SUBMISSION_ID]);

        self::assertSame(500, $receiver->receive('SIMILARITY_COMPLETE', hash_hmac('sha256', $body, ''), $body)->status);
        self::assertSame([], $this->storedEvents());
        self::assertTrue($this->logs()->hasErrorThatContains('no signing secret configured'));
    }

    public function testTheEventTypeHeaderIsCleanedBeforeBeingLoggedOrStored(): void
    {
        $body = (string)json_encode(['submission_id' => self::SUBMISSION_ID]);
        $this->receiver()->receive("pdf_status\n<script>" . str_repeat('A', 9000), 'bad', $body);
        $this->receive('similarity_complete', $body);

        self::assertSame(str_pad('PDF_STATUSSCRIPT', WebhookEventRepository::EVENT_TYPE_MAX_LENGTH, 'A'), $this->logs()->getRecords()[0]->context['event_type']);
        self::assertSame([['SIMILARITY_COMPLETE', self::SUBMISSION_ID, 'QUEUED', $body]], $this->storedEvents(), 'a lower-case type is still recognized');
    }

    public function testAnIdThatIsNotATurnitinIdIsNeitherStoredNorQueued(): void
    {
        $response = $this->receive('SIMILARITY_COMPLETE', (string)json_encode(['submission_id' => str_repeat('é', 40)]));

        self::assertSame(201, $response->status);
        self::assertSame([null, 'FAILED'], [$this->storedEvents()[0][1], $this->storedEvents()[0][2]]);
        self::assertSame([], $this->bus()->dispatched);
    }

    public function testAReSentEventWaitingInTheQueueIsNotQueuedAgain(): void
    {
        // Turnitin did not get our 201 and sends the event again; the worker has not handled the first copy yet
        $body = (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'status' => 'COMPLETE']);
        $this->receive('SIMILARITY_COMPLETE', $body);

        self::assertSame(201, $this->receive('SIMILARITY_COMPLETE', $body)->status);
        self::assertCount(1, $this->bus()->dispatched);
    }

    public function testAReSentEventAlreadyHandledIsAcknowledgedWithoutQueuingItAgain(): void
    {
        $body = (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'status' => 'COMPLETE']);
        $this->receive('SIMILARITY_COMPLETE', $body);
        $this->events()->markProcessed(1);

        $response = $this->receive('SIMILARITY_COMPLETE', $body);

        self::assertSame(201, $response->status);
        self::assertCount(1, $this->storedEvents());
        self::assertCount(1, $this->bus()->dispatched);
        self::assertTrue($this->logs()->hasInfoThatContains('already received'));
    }

    public function testARegeneratedReportIsANewEvent(): void
    {
        $this->receive('SIMILARITY_COMPLETE', (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'time_generated' => '2026-11-24T10:00:00Z']));
        $this->receive('SIMILARITY_COMPLETE', (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'time_generated' => '2026-11-24T11:00:00Z']));

        self::assertCount(2, $this->storedEvents());
        self::assertEquals([new SimilarityCompletedMessage(self::SUBMISSION_ID, 1), new SimilarityCompletedMessage(self::SUBMISSION_ID, 2)], $this->bus()->dispatched);
    }

    public function testWhenTheQueueFailsTheAnswerIs500AndTheReSentEventIsQueued(): void
    {
        $body = (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'status' => 'COMPLETE']);
        $response = $this->receiver(queue: $this->queue(new FlakyMessageBus(1)))->receive('SIMILARITY_COMPLETE', WebhookSignature::sign(self::KEY, $body), $body);

        self::assertSame([500, 'Temporary failure'], [$response->status, $response->body]);
        self::assertSame('RECEIVED', $this->storedEvents()[0][2], 'stored: the re-sent event will be queued');
        self::assertTrue($this->logs()->hasErrorThatContains('Turnitin will send it again'));

        // Turnitin sends it again (byte-identical) once the transport is back
        self::assertSame(201, $this->receive('SIMILARITY_COMPLETE', $body)->status);
        self::assertCount(1, $this->storedEvents());
        self::assertEquals([new SimilarityCompletedMessage(self::SUBMISSION_ID, 1)], $this->bus()->dispatched);
    }

    public function testWhenTheEventCannotBeStoredTheAnswerIs500(): void
    {
        $events = new class extends WebhookEventRepository {
            public function record(string $eventType, ?string $submissionId, string $rawBody): RecordedWebhookEvent
            {
                throw new Zend_Db_Exception('MySQL server has gone away');
            }
        };
        $body = (string)json_encode(['submission_id' => self::SUBMISSION_ID]);

        $response = $this->receiver(events: $events)->receive('SIMILARITY_COMPLETE', WebhookSignature::sign(self::KEY, $body), $body);

        self::assertSame(500, $response->status);
        self::assertSame([], $this->bus()->dispatched);
    }

    public function testAnEventTypeTheIntegrationDoesNotConsumeIsLoggedIgnoredAndAcknowledged(): void
    {
        foreach (['SIMILARITY_UPDATED', 'GROUP_ATTACHMENT_COMPLETE', 'A_FUTURE_EVENT', null] as $i => $type) {
            $response = $this->receive($type, (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'n' => $i]));
            self::assertSame(201, $response->status);
        }

        self::assertSame([], $this->bus()->dispatched);
        self::assertSame(['IGNORED'], array_values(array_unique(array_column($this->storedEvents(), 2))));
        self::assertSame(['SIMILARITY_UPDATED', 'GROUP_ATTACHMENT_COMPLETE', 'A_FUTURE_EVENT', ''], array_column($this->storedEvents(), 0));
        self::assertTrue($this->logs()->hasNoticeThatContains('does not consume'));
    }

    public function testASignedBodyThatIsNotJsonIsAcknowledgedAndNotStored(): void
    {
        $response = $this->receive('SIMILARITY_COMPLETE', 'not json');

        self::assertSame(201, $response->status);
        self::assertSame([], $this->storedEvents());
        self::assertTrue($this->logs()->hasErrorThatContains('not JSON'));
    }

    public function testAConsumedEventWithoutSubmissionIdIsStoredAsFailedAndAcknowledged(): void
    {
        $response = $this->receive('PDF_STATUS', (string)json_encode(['pdf_id' => 'pdf-9', 'status' => 'SUCCESS']));

        self::assertSame(201, $response->status);
        self::assertSame([['PDF_STATUS', null, 'FAILED', '{"pdf_id":"pdf-9","status":"SUCCESS"}']], $this->storedEvents());
        self::assertSame([], $this->bus()->dispatched);
        self::assertTrue($this->logs()->hasErrorThatContains('polling backstop'));
    }

    public function testAnEventTypeLongerThanTheColumnIsStoredCropped(): void
    {
        $this->receive(str_repeat('X', 60), '{"a":1}');

        self::assertSame(str_repeat('X', WebhookEventRepository::EVENT_TYPE_MAX_LENGTH), $this->storedEvents()[0][0]);
    }

    public function testNoRecordIsBelowNoticeExceptTheReceiptLine(): void
    {
        $this->receive('SIMILARITY_COMPLETE', (string)json_encode(['submission_id' => self::SUBMISSION_ID]));

        self::assertSame([Level::Info->value], array_values(array_unique(array_map(static fn(LogRecord $r): int => $r->level->value, $this->logs()->getRecords()))));
    }

    private function receive(?string $eventType, string $body): WebhookResponse
    {
        return $this->receiver()->receive($eventType, WebhookSignature::sign(self::KEY, $body), $body);
    }

    private function receiver(?WebhookSignature $signature = null, ?WebhookEventRepository $events = null, ?TcaQueue $queue = null): WebhookReceiver
    {
        return new WebhookReceiver(
            $signature ?? new WebhookSignature(self::KEY),
            $events ?? $this->events(),
            $queue ?? $this->queue($this->bus()),
            new Logger('tca', [$this->logs()])
        );
    }

    private function queue(MessageBusInterface $bus): TcaQueue
    {
        return self::queueOver($bus);
    }

    /** @return list<array{0: string, 1: ?string, 2: string, 3: string}> event type, submission id, status, payload */
    private function storedEvents(): array
    {
        self::assertNotNull($this->db);
        $rows = $this->db->fetchAll('SELECT event_type, submission_id, status, payload FROM tca_webhook_events ORDER BY id');

        return array_map(static fn(array $row): array => [(string)$row['event_type'], $row['submission_id'], (string)$row['status'], (string)$row['payload']], $rows);
    }

    private function events(): WebhookEventRepository
    {
        self::assertNotNull($this->events);

        return $this->events;
    }

    private function bus(): SpyMessageBus
    {
        self::assertNotNull($this->bus);

        return $this->bus;
    }

    private function logs(): TestHandler
    {
        self::assertNotNull($this->logs);

        return $this->logs;
    }
}
