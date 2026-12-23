<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

use DateInterval;
use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Exception\OutcomeUnknownException;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use Psr\Log\LoggerInterface;

/**
 * Resumes a check at the step it stopped at (tca:retry, spec §4.11), without billing a new submission.
 *
 * - FAILED or STALLED: put back in the state it was blocked in (SubmissionRepository::resume()). Before Turnitin
 *   processing (manuscript, creation, upload), its CheckSimilarityMessage is queued again; waiting for Turnitin
 *   (report, PDF), Turnitin is asked at once, as the polling backstop would.
 * - QUEUED or CREATED for a long time (message lost, worker stopped): its CheckSimilarityMessage is queued again.
 *   Harmless if the first one is still in the queue: the conditional transitions let only one create the submission,
 *   and Turnitin refuses a second upload (FileAlreadyUploadedException).
 * - Blocked during POST /submissions, or left in CREATING for more than 12 hours: Turnitin may have billed a
 *   submission whose id is unknown. Only resumed with $force, after an operator checked the Turnitin console, and
 *   then from QUEUED (a new submission).
 */
final readonly class CheckRetrier
{
    public function __construct(
        private SubmissionRepository $checks,
        private TcaQueue $queue,
        private PendingChecksPoller $poller,
        private LoggerInterface $logger
    ) {
    }

    public function retry(SubmissionRecord $check, bool $force = false): RetryOutcome
    {
        if (in_array($check->state, [SubmissionState::QUEUED, SubmissionState::CREATED], true)) {
            // A new wait starts: the panel shows the check running again instead of not taken up for 12 hours
            $this->checks->restartWait($check->id, $check->state);

            return $this->requeue($check);
        }

        if ($this->interruptedDuringCreation($check)) {
            $check = $this->checks->get($check->id);
        }

        if ($check->needsManualCheck() && !$force) {
            return RetryOutcome::NEEDS_MANUAL_CHECK;
        }

        $resumedAt = $this->checks->resume($check->id, $force);

        if (!$resumedAt instanceof SubmissionState) {
            return RetryOutcome::NOTHING_TO_RETRY;
        }

        $this->logger->info('Turnitin check resumed by tca:retry', $check->logContext() + ['resumed_at' => $resumedAt->value, 'forced' => $force]);

        if (in_array($resumedAt, SubmissionState::awaitingWebhook(), true)) {
            $this->poller->pollOne($this->checks->get($check->id), $this->queue->dispatch(...));

            return RetryOutcome::POLLED;
        }

        return $this->requeue($check);
    }

    /**
     * A check left in CREATING beyond the worker retries (worker killed, database down when the submission id came
     * back, message in the failure transport): blocked as the worker would have, for a manual check.
     */
    private function interruptedDuringCreation(SubmissionRecord $check): bool
    {
        $limit = $this->poller->now()->sub(new DateInterval(PendingChecksPoller::WORKER_WAIT));

        return $check->state === SubmissionState::CREATING
            && $check->statusChangedAt <= $limit
            && $this->checks->markFailed($check->id, new OutcomeUnknownException('POST /submissions: interrupted, the submission may have been created', 'POST /submissions'));
    }

    private function requeue(SubmissionRecord $check): RetryOutcome
    {
        $this->queue->dispatch(new CheckSimilarityMessage($check->id, $check->docId));

        return RetryOutcome::REQUEUED;
    }
}
