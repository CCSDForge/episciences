<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Operations;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Episciences\Tca\Operations\PendingChecksPoller;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Repository\WebhookEventRepository;
use GuzzleHttp\Psr7\Response;
use Monolog\Logger;
use unit\library\Episciences\Tca\Messenger\HandlerTestCase;

/**
 * The handler test environment (SQLite, MockHandler, spied queue) with a clock the test moves forward.
 */
abstract class OperationsTestCase extends HandlerTestCase
{
    protected ?DateTimeImmutable $now = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new DateTimeImmutable('2026-11-24 10:00:00', new DateTimeZone('UTC'));
        $clock = fn(): DateTimeImmutable => $this->now();
        $this->checks = new SubmissionRepository($this->db(), $clock);
        $this->events = new WebhookEventRepository($this->db(), $clock);
    }

    /** A check of the DOCID with its own paper (1000 + DOCID) and Turnitin submission ("submission-<docid>"). */
    protected function checkOfDocId(int $docId, SubmissionState $state): int
    {
        return $this->checkInState($state, $docId, 'submission-' . $docId, 1000 + $docId);
    }

    protected function later(string $interval): void
    {
        $this->now = $this->now()->add(new DateInterval($interval));
    }

    protected function now(): DateTimeImmutable
    {
        self::assertNotNull($this->now);

        return $this->now;
    }

    protected function poller(): PendingChecksPoller
    {
        return new PendingChecksPoller($this->context()->client, $this->checks(), $this->events(), $this->logger(), $this->now(...));
    }

    protected function logger(): Logger
    {
        return new Logger('tca', [$this->logs()]);
    }

    /** @param array<string, mixed> $extra */
    protected static function submissionJson(string $status, array $extra = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string)json_encode(['id' => self::SUBMISSION_ID, 'status' => $status] + $extra));
    }

    protected static function similarityJson(string $status): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string)json_encode(['submission_id' => self::SUBMISSION_ID, 'status' => $status, 'overall_match_percentage' => 12]));
    }
}
