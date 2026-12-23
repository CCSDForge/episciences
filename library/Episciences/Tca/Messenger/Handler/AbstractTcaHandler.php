<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Handler;

use Closure;
use Episciences\Tca\Contract\ManuscriptSourceException;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Messenger\Message\TcaMessage;
use Episciences\Tca\Report\ReportStorageException;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use InvalidArgumentException;
use Throwable;

/**
 * Error policy shared by the Turnitin handlers (spec §4.8):
 * - a retryable failure (Turnitin unreachable, 429/5xx after the HTTP retries, manuscript repository unreachable)
 *   is rethrown: Messenger retries the message over 8 hours, then FailedCheckListener marks the check FAILED;
 * - a final failure (4xx, outcome of a creation unknown, unusable answer, report storage unusable, invalid data)
 *   marks the check FAILED at once, and the message is acknowledged: retrying would give the same answer, and
 *   tca:retry resumes the check from its state once the cause is fixed.
 *
 * In maintenance mode, every message is put back in the queue with a delay, without using up its retries.
 */
abstract class AbstractTcaHandler
{
    public function __construct(protected readonly HandlerContext $context)
    {
    }

    /** True when the message was deferred because of the maintenance mode. */
    protected function deferredForMaintenance(TcaMessage $message): bool
    {
        if (!$this->context->maintenance->isOn()) {
            return false;
        }

        $this->context->queue->defer($message, HandlerContext::MAINTENANCE_DEFERRAL_SECONDS);
        $this->context->logger->info('Turnitin maintenance mode: message deferred', [
            'message' => $message::class,
            'check_id' => $message->checkId(),
            'submission_id' => $message->submissionId(),
        ]);

        return true;
    }

    /**
     * Runs a step of the check, applying the error policy.
     *
     * @param Closure(): void $step
     * @throws Throwable a retryable failure, or an unexpected error (bug, database), for Messenger to retry
     */
    protected function run(SubmissionRecord $check, Closure $step): void
    {
        try {
            $step();
        } catch (InvalidArgumentException | ReportStorageException $e) {
            $this->fail($check, $e);
        } catch (TcaApiException | ManuscriptSourceException $e) {
            if ($e->isRetryable()) {
                $this->context->logger->warning('Turnitin check step failed, the message will be retried', $check->logContext() + [
                    'reason' => SubmissionRepository::reason($e),
                ]);

                throw $e;
            }

            $this->fail($check, $e);
        }
    }

    protected function fail(SubmissionRecord $check, Throwable $cause): void
    {
        $this->context->checks->markFailed($check->id, $cause);
        $this->context->logger->warning('Turnitin check blocked until tca:retry', $check->logContext() + [
            'reason' => SubmissionRepository::reason($cause),
        ]);
    }

    /**
     * Ends the check in ERROR (final, spec §4.7) and logs it: support has no other trace of it than tca:status.
     * Nothing is logged when the check was already ended or purged meanwhile.
     */
    protected function endInError(SubmissionRecord $check, string $errorCode): void
    {
        if ($this->context->checks->markError($check->id, $errorCode)) {
            $this->context->logger->warning(
                'Turnitin check ended in error',
                ['error_code' => SubmissionRepository::storableErrorCode($errorCode)] + $this->context->checks->get($check->id)->logContext()
            );
        }
    }

    /**
     * The check of a webhook or polling message; null (and the event marked ignored) when no check has this
     * Turnitin submission, a submission of another integration scope. A purged check is null too, and the events of
     * its submission received since the purge are deleted: their payloads must not outlive the erasure.
     */
    protected function checkOf(string $submissionId, ?int $webhookEventId): ?SubmissionRecord
    {
        $check = $this->context->checks->findBySubmissionId($submissionId);

        if ($check?->state === SubmissionState::PURGED) {
            $this->context->events->deleteForSubmission($submissionId);
            $this->context->logger->info('Turnitin event for a purged check: deleted', $check->logContext());

            return null;
        }

        if (!$check instanceof SubmissionRecord) {
            $this->context->logger->warning('Turnitin event for an unknown submission, ignored', ['submission_id' => $submissionId]);

            if ($webhookEventId !== null) {
                $this->context->events->markIgnored($webhookEventId);
            }
        }

        return $check;
    }

    protected function processed(?int $webhookEventId): void
    {
        if ($webhookEventId !== null) {
            $this->context->events->markProcessed($webhookEventId);
        }
    }
}
