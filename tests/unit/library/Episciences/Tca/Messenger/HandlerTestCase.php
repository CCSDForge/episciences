<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Messenger;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Episciences\Tca\Client;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Messenger\Handler\HandlerContext;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Repository\WebhookEventRepository;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\PromiseInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Tca\Repository\ChecksInState;
use unit\library\Episciences\Tca\Repository\TcaTestDatabase;
use unit\library\Episciences\Tca\TcaTestTrait;
use Zend_Db_Adapter_Pdo_Sqlite;

/**
 * Real repositories on SQLite, the real client on a MockHandler (one HTTP attempt, so that each queued answer is one
 * call), a spied queue and an in-memory maintenance switch.
 */
abstract class HandlerTestCase extends TestCase
{
    use TcaTestTrait;
    use ChecksInState;

    protected const string SUBMISSION_ID = 'e884f478-9757-41c7-80da-37b94ebb2838';

    protected ?Zend_Db_Adapter_Pdo_Sqlite $db = null;
    protected ?SubmissionRepository $checks = null;
    protected ?WebhookEventRepository $events = null;
    protected ?MockHandler $turnitin = null;
    protected ?SpyMessageBus $bus = null;
    protected ?InMemoryMaintenanceSwitch $maintenance = null;
    protected ?TestHandler $logs = null;
    /** Current time of the repositories and of the handlers: later() moves it on */
    protected ?DateTimeImmutable $now = null;
    /** @var list<RequestInterface> */
    protected array $sent = [];
    /** @var list<string> */
    protected array $sentBodies = [];

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-11-24 10:00:00', new DateTimeZone('UTC'));
        $clock = fn(): DateTimeImmutable => $this->now();
        $this->db = TcaTestDatabase::create();
        $this->checks = new SubmissionRepository($this->db, $clock);
        $this->events = new WebhookEventRepository($this->db, $clock);
        $this->turnitin = new MockHandler();
        $this->bus = new SpyMessageBus();
        $this->maintenance = new InMemoryMaintenanceSwitch();
        $this->logs = new TestHandler();
    }

    protected function now(): DateTimeImmutable
    {
        self::assertNotNull($this->now);

        return $this->now;
    }

    protected function later(string $interval): void
    {
        $this->now = $this->now()->add(new DateInterval($interval));
    }

    protected function context(): HandlerContext
    {
        $logger = new Logger('tca', [$this->logs()]);

        return new HandlerContext(
            $this->checks(),
            $this->events(),
            Client::create(self::tcaConfig(), $logger, $this->recorder(), new RetryPolicy(maxAttempts: 1)),
            self::queueOver($this->bus(), logger: $logger),
            $this->maintenance(),
            $logger,
            $this->now(...)
        );
    }

    /** Guzzle handler answering with the queued Turnitin answers, and recording each request (calls()). */
    protected function recorder(): \Closure
    {
        return function (RequestInterface $request, array $options): PromiseInterface {
            $this->sent[] = $request;
            $this->sentBodies[] = $request->getBody()->getContents();

            return ($this->turnitin)($request, $options);
        };
    }

    /** Queues Turnitin answers, in order. */
    protected function turnitinAnswers(ResponseInterface|Throwable|callable ...$answers): void
    {
        self::assertNotNull($this->turnitin);

        foreach ($answers as $answer) {
            $this->turnitin->append($answer);
        }
    }

    /** A check of the DOCID moved to the state through the real transitions. */
    protected function checkInState(SubmissionState $state, int $docId = 5678, string $submissionId = self::SUBMISSION_ID, int $paperId = 1234): int
    {
        $record = $this->checks()->create($docId, $paperId, 3, 42, 7);
        self::assertNotNull($record);
        self::advance($this->checks(), $record->id, $state, $submissionId, 'pdf-1');

        return $record->id;
    }

    /** Stores a journal setting, as the journal settings page does. */
    protected function journalSetting(int $rvId, string $name, string $value): void
    {
        $this->db()->insert('REVIEW_SETTING', ['RVID' => $rvId, 'SETTING' => $name, 'VALUE' => $value]);
    }

    protected function stateOf(int $checkId): SubmissionState
    {
        return $this->checks()->get($checkId)->state;
    }

    /** @return list<string> "METHOD path" of each call made to Turnitin */
    protected function calls(): array
    {
        return array_map(static fn(RequestInterface $r): string => $r->getMethod() . ' ' . $r->getUri()->getPath(), $this->sent);
    }

    protected function eventStatus(int $eventId): string
    {
        return (string)$this->db()->fetchOne('SELECT status FROM tca_webhook_events WHERE id = ?', [$eventId]);
    }

    protected function checks(): SubmissionRepository
    {
        self::assertNotNull($this->checks);

        return $this->checks;
    }

    protected function events(): WebhookEventRepository
    {
        self::assertNotNull($this->events);

        return $this->events;
    }

    protected function bus(): SpyMessageBus
    {
        self::assertNotNull($this->bus);

        return $this->bus;
    }

    protected function maintenance(): InMemoryMaintenanceSwitch
    {
        self::assertNotNull($this->maintenance);

        return $this->maintenance;
    }

    protected function logs(): TestHandler
    {
        self::assertNotNull($this->logs);

        return $this->logs;
    }

    protected function db(): Zend_Db_Adapter_Pdo_Sqlite
    {
        self::assertNotNull($this->db);

        return $this->db;
    }
}
