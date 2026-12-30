<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Episciences\Tca\Client;
use Episciences\Tca\Dto\PdfStatus;
use Episciences\Tca\Dto\SimilarityStatus;
use Episciences\Tca\Dto\SubmissionStatus;
use Episciences\Tca\Dto\WebhookEventType;
use Episciences\Tca\Exception\NotFoundException;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Messenger\Message\TcaMessage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Repository\WebhookEventRepository;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Polling backstop (spec §4.9): makes up for lost webhooks, which Turnitin only re-sends for about 25 hours.
 *
 * A check waiting for a webhook for 30 minutes is asked to Turnitin, then every 30 minutes. When Turnitin has finished
 * the step, the message the webhook would have triggered is handed to $sink (the queue, or the handler itself for
 * tca:status --refresh): the handlers do the rest, as for a webhook, and ignore a duplicate. When Turnitin still
 * shows no progress after 48 hours, or refuses the request for good, the check is marked STALLED. A transient failure
 * never stalls a check: it is asked again at the next run.
 *
 * Checks still waiting for the worker (QUEUED, CREATING, CREATED) are only reported: their message is in the queue
 * (worker stopped, maintenance just ended) or in the dispatch-failure store, and marking them STALLED would make the
 * worker ignore that message when it comes.
 */
final readonly class PendingChecksPoller
{
    /** First poll, and interval between two polls of a check. */
    public const string POLL_INTERVAL = 'PT30M';
    /** Polling ends: the check is marked STALLED. */
    public const string STALL_AFTER = 'PT48H';
    /** Beyond the Messenger retries (8 hours) and the redelivery delay (4 hours): the message is probably lost. */
    public const string WORKER_WAIT = 'PT12H';
    /**
     * A step found finished without its webhook, and no webhook received for this long: the webhook route is probably
     * broken (certificate, firewall, proxy). Counting the missing webhooks of one run instead (more than 10, spec §4.9)
     * would hardly ever alert: a run covers 10 minutes, and a platform starts a few checks a day.
     */
    public const string WEBHOOK_SILENCE_ALERT = 'PT24H';

    /** Webhook announcing the end of the step each state waits for. */
    private const array AWAITED_EVENT = [
        'UPLOADED' => WebhookEventType::SUBMISSION_COMPLETE,
        'REPORT_REQUESTED' => WebhookEventType::SIMILARITY_COMPLETE,
        'PDF_REQUESTED' => WebhookEventType::PDF_STATUS,
    ];

    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param (Closure(): DateTimeImmutable)|null $clock defaults to the current time
     */
    public function __construct(
        private Client $client,
        private SubmissionRepository $checks,
        private WebhookEventRepository $events,
        private LoggerInterface $logger,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }

    /**
     * One run of the backstop, for the cron (every 10 minutes).
     *
     * @param Closure(TcaMessage): void $sink
     */
    public function run(Closure $sink, int $limit): PollReport
    {
        $outcomes = array_fill_keys(array_map(static fn(PollOutcome $o): string => $o->value, PollOutcome::cases()), 0);
        $missing = 0;
        $stalled = [];
        $due = $this->checks->dueForPolling(new DateInterval(self::POLL_INTERVAL), $limit);

        foreach ($due as $check) {
            $outcome = $this->pollOne($check, $sink)->outcome;
            $outcomes[$outcome->value]++;
            $missing += $outcome === PollOutcome::PROGRESS && !$this->webhookReceived($check) ? 1 : 0;

            if (in_array($outcome, [PollOutcome::WAITING, PollOutcome::REFUSED], true) && $this->isOverdue($check) && $this->checks->markStalled($check->id, $check->state)) {
                $stalled[] = $check->id;
                $this->logger->warning('Turnitin check stalled: no progress at Turnitin within 48 hours', $check->logContext() + ['poll' => $outcome->value]);
            }
        }

        if ($missing > 0 && !$this->events->anyReceivedSince($this->now()->sub(new DateInterval(self::WEBHOOK_SILENCE_ALERT)))) {
            $this->logger->critical('Turnitin webhooks are not received: check the callback route (certificate, firewall, proxy)', [
                'steps_finished_without_webhook' => $missing,
                'no_webhook_received_for' => self::WEBHOOK_SILENCE_ALERT,
            ]);
        }

        return new PollReport(
            count($due),
            $outcomes[PollOutcome::PROGRESS->value],
            $missing,
            $outcomes[PollOutcome::ERROR->value] + $outcomes[PollOutcome::REFUSED->value],
            $stalled,
            $this->reportStuckBeforeTurnitin($limit)
        );
    }

    /**
     * Asks Turnitin about the step the check is waiting for, and hands the message over when the step is finished.
     *
     * @param Closure(TcaMessage): void $sink
     */
    public function pollOne(SubmissionRecord $check, Closure $sink): PollResult
    {
        if ($check->submissionId === null || !in_array($check->state, SubmissionState::awaitingWebhook(), true)) {
            return new PollResult(PollOutcome::WAITING, 'not waiting for Turnitin');
        }

        try {
            [$message, $status] = $this->ask($check, $check->submissionId);
        } catch (TcaApiException | InvalidArgumentException $e) {
            $this->checks->markPolled($check->id);
            $refused = !$e instanceof TcaApiException || !$e->isRetryable();
            $this->logger->warning('Turnitin check could not be polled', $check->logContext() + ['reason' => SubmissionRepository::reason($e)]);

            return new PollResult($refused ? PollOutcome::REFUSED : PollOutcome::ERROR, SubmissionRepository::reason($e));
        }

        $this->checks->markPolled($check->id);

        if (!$message instanceof TcaMessage) {
            return new PollResult(PollOutcome::WAITING, $status);
        }

        $this->logger->info('Turnitin step finished: handed over by the polling backstop', $check->logContext() + ['turnitin_status' => $status]);
        $sink($message);

        return new PollResult(PollOutcome::PROGRESS, $status);
    }

    /**
     * @return array{0: TcaMessage|null, 1: string} the message to hand over (null while Turnitin is working), the status
     * @throws TcaApiException
     * @throws InvalidArgumentException the stored submission or PDF id is not a Turnitin id
     */
    private function ask(SubmissionRecord $check, string $submissionId): array
    {
        if ($check->state === SubmissionState::UPLOADED) {
            $submission = $this->client->getSubmission($submissionId);
            $finished = in_array($submission->status, [SubmissionStatus::COMPLETE, SubmissionStatus::ERROR], true);

            return [$finished ? SubmissionCompletedMessage::fromSubmission($submission) : null, $submission->status->value];
        }

        if ($check->state === SubmissionState::REPORT_REQUESTED) {
            $report = $this->client->getSimilarityReport($submissionId);
            $finished = $report->status === SimilarityStatus::COMPLETE;

            return [$finished ? new SimilarityCompletedMessage($submissionId) : null, $report->status->value];
        }

        try {
            $status = $this->client->getPdfStatus($submissionId, (string)$check->pdfId);
        } catch (NotFoundException) {
            // Expired at Turnitin (kept 14 days): handled as a failed rendering, so that a new PDF is requested
            $status = PdfStatus::FAILED;
        }
        $finished = in_array($status, [PdfStatus::SUCCESS, PdfStatus::FAILED], true);

        return [$finished ? new PdfStatusMessage($submissionId, $check->pdfId, $status->value) : null, $status->value];
    }

    /** The webhook of the step arrived: it waits in the queue (worker backlog, maintenance), it is not lost. */
    private function webhookReceived(SubmissionRecord $check): bool
    {
        $event = self::AWAITED_EVENT[$check->state->value] ?? null;

        return $event !== null && $this->events->receivedSince((string)$check->submissionId, $event->value, $check->statusChangedAt);
    }

    private function isOverdue(SubmissionRecord $check): bool
    {
        return $check->statusChangedAt <= $this->now()->sub(new DateInterval(self::STALL_AFTER));
    }

    /**
     * One log entry per run, not one per check: the cron runs every 10 minutes.
     *
     * @return list<int>
     */
    private function reportStuckBeforeTurnitin(int $limit): array
    {
        $stuck = $this->checks->stuckSince(SubmissionState::beforeTurnitinProcessing(), new DateInterval(self::WORKER_WAIT), $limit);
        $ids = array_map(static fn(SubmissionRecord $check): int => $check->id, $stuck);

        if ($ids !== []) {
            $this->logger->warning(
                'Turnitin checks waiting for the worker for more than 12 hours: is the tca worker running? Once it is, tca:retry <docid> queues them again (a check interrupted during its creation is blocked for a manual check)',
                ['check_ids' => $ids]
            );
        }

        return $ids;
    }
}
